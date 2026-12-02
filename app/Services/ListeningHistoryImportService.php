<?php

namespace App\Services;

use App\Models\TrackFeedback;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use ZipArchive;

class ListeningHistoryImportService
{
    public function fromZip(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages([
                'history' => 'This file could not be opened as a ZIP archive.',
            ]);
        }

        try {
            $files = $this->audioFiles($zip);

            // Roll back the entire import if any selected file contains invalid data.
            $result = DB::transaction(fn (): array => $this->importFiles($zip, $files));
        } finally {
            $zip->close();
        }

        Cache::forget('discovery.pool');

        return $result;
    }

    private function audioFiles(ZipArchive $zip): array
    {
        $files = [];
        $size = 0;

        // Select audio history files without extracting the archive.
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $file = $zip->statIndex($index);

            if (! preg_match('~(^|/)Streaming_History_Audio_[^/]+\.json$~i', $file['name'])) {
                continue;
            }

            $files[] = $index;
            $size += $file['size'];

            if (count($files) > 100 || $file['size'] > 32 * 1024 * 1024 || $size > 200 * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'history' => 'This export is too large to import.',
                ]);
            }
        }

        if (! $files) {
            throw ValidationException::withMessages([
                'history' => 'No extended audio history was found. Upload the Spotify Extended Streaming History ZIP.',
            ]);
        }

        return $files;
    }

    private function importFiles(ZipArchive $zip, array $files): array
    {
        $imported = 0;
        $listens = 0;
        $timestamp = now();

        foreach ($files as $index) {
            $result = $this->importFile($zip, $index, $timestamp);
            $imported += $result['imported'];
            $listens += $result['listens'];
        }

        if (! $listens) {
            throw ValidationException::withMessages([
                'history' => 'This export contains no usable music history.',
            ]);
        }

        return [
            'imported' => $imported,
            'duplicates' => $listens - $imported,
        ];
    }

    private function importFile(ZipArchive $zip, int $index, Carbon $timestamp): array
    {
        try {
            $rows = json_decode($zip->getFromIndex($index), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages([
                'history' => 'One of the audio history files contains invalid JSON. Nothing was imported.',
            ]);
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw ValidationException::withMessages([
                'history' => 'An audio history file has an unsupported format. Nothing was imported.',
            ]);
        }

        $batch = [];
        $imported = 0;
        $listens = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'history' => 'An audio history record is invalid. Nothing was imported.',
                ]);
            }

            $event = $this->listeningEvent($row, $timestamp);

            if (! $event) {
                continue;
            }

            $batch[] = $event;
            $listens++;

            // Insert in small batches to keep memory usage bounded.
            if (count($batch) === 500) {
                $imported += DB::table('listening_events')->insertOrIgnore($batch);
                $batch = [];
            }
        }

        if ($batch) {
            $imported += DB::table('listening_events')->insertOrIgnore($batch);
        }

        return [
            'imported' => $imported,
            'listens' => $listens,
        ];
    }

    private function listeningEvent(array $row, Carbon $timestamp): ?array
    {
        $uri = $row['spotify_track_uri'] ?? null;

        // Podcasts and unavailable recordings are not music preference signals.
        if (! is_string($uri) || ! preg_match('/^spotify:track:([A-Za-z0-9]{22})$/', $uri, $matches)) {
            return null;
        }

        $title = $row['master_metadata_track_name'] ?? null;
        $artist = $row['master_metadata_album_artist_name'] ?? null;
        $playedAt = $row['ts'] ?? null;
        $duration = $row['ms_played'] ?? null;
        $skipped = $row['skipped'] ?? null;

        if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 2000
            || ! is_string($artist) || trim($artist) === '' || mb_strlen($artist) > 500
            || ! is_string($playedAt) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $playedAt)
            || ! is_int($duration) || $duration < 0 || $duration > 2147483647
            || ($skipped !== null && ! is_bool($skipped))) {
            throw ValidationException::withMessages([
                'history' => 'An audio history record has missing or invalid music data. Nothing was imported.',
            ]);
        }

        try {
            $originalDate = substr($playedAt, 0, 19);
            $playedAt = Carbon::parse($playedAt)->utc();

            if ($playedAt->format('Y-m-d\TH:i:s') !== $originalDate) {
                throw new \RuntimeException('Invalid date.');
            }
        } catch (\Exception) {
            throw ValidationException::withMessages([
                'history' => 'An audio history record has an invalid date. Nothing was imported.',
            ]);
        }

        // Keep music preference fields and deduplicate repeated imports.
        return [
            'event_key' => hash('sha256', $uri . '|' . $playedAt->toISOString() . '|' . $duration),
            'spotify_id' => $matches[1],
            'track_key' => TrackFeedback::getTrackKey($title, $artist),
            'title' => $title,
            'artist' => $artist,
            'played_at' => $playedAt->format('Y-m-d H:i:s'),
            'ms_played' => $duration,
            'skipped' => $skipped,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }
}
