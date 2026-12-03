<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MusicDiscoveryService
{
    public function searchTracks(string $query): array
    {
        // Match every search term against track titles or artist names.
        $query = collect(preg_split('/\s+/u', trim($query)))->map(function (string $term): string {
            $term = addcslashes($term, '\\"');

            return '(recording:"' . $term . '" OR artist:"' . $term . '")';
        })->implode(' AND ');
        $data = $this->get('https://musicbrainz.org/ws/2/recording/', [
            'query' => $query,
            'fmt' => 'json',
            'limit' => 20,
        ]);

        return collect($data['recordings'] ?? [])->map(function (array $recording): array {
            return [
                'recording_mbid' => $recording['id'],
                'artist_mbid' => $recording['artist-credit'][0]['artist']['id'] ?? null,
                'title' => $recording['title'],
                'artist' => collect($recording['artist-credit'] ?? [])
                    ->map(fn (array $credit): string => ($credit['name'] ?? $credit['artist']['name'] ?? '') . ($credit['joinphrase'] ?? ''))
                    ->implode(''),
            ];
        })->filter(fn (array $track): bool => Str::isUuid($track['artist_mbid'] ?? ''))
            ->unique(fn (array $track): string => mb_strtolower($track['artist'] . '|' . $track['title']))
            ->values()
            ->all();
    }

    public function findRecording(string $title, string $artist): ?array
    {
        $recordings = $this->get('https://labs.api.listenbrainz.org/recording-search/json', [
            'query' => $artist . ' ' . $title,
        ]);

        // Fuzzy search also returns covers and live versions; require matching names.
        return collect($recordings)->first(fn (array $recording): bool => mb_strtolower(trim($recording['recording_name'])) === mb_strtolower(trim($title))
            && (mb_strtolower(trim($recording['artist_credit_name'])) === mb_strtolower(trim($artist))
                || str_starts_with(mb_strtolower($recording['artist_credit_name']), mb_strtolower($artist) . ' feat.')
                || str_starts_with(mb_strtolower($recording['artist_credit_name']), mb_strtolower($artist) . ' & ')));
    }

    public function getRecommendations(array $seeds, array $excluded): array
    {
        $candidates = [];
        $error = null;
        $excluded = array_merge($excluded, array_column($seeds, 'recording_mbid'));

        foreach ($seeds as $seed) {
            try {
                $recordings = $this->get('https://labs.api.listenbrainz.org/similar-recordings/json', [
                    'recording_mbids' => $seed['recording_mbid'],
                    'algorithm' => 'session_based_days_7500_session_300_contribution_5_threshold_15_limit_50_skip_30_top_n_listeners_1000',
                ]);
            } catch (ConnectionException | RequestException | LockTimeoutException $exception) {
                $error = $exception;

                continue;
            }

            $highestScore = collect($recordings)->max('score') ?: 1;

            foreach (collect($recordings)->sortByDesc('score')->unique('recording_mbid') as $recording) {
                $recordingId = $recording['recording_mbid'];

                if (! Str::isUuid($recordingId) || in_array($recordingId, $excluded, true)
                    || empty($recording['recording_name']) || empty($recording['artist_credit_name'])) {
                    continue;
                }

                $candidates[$recordingId] ??= [
                    'recording_mbid' => $recordingId,
                    'artist_mbid' => $recording['artist_credit_mbids'][0] ?? null,
                    'title' => $recording['recording_name'],
                    'artist' => $recording['artist_credit_name'],
                    'cover_url' => ! empty($recording['caa_release_mbid']) && Str::isUuid($recording['caa_release_mbid'])
                        ? 'https://coverartarchive.org/release/' . $recording['caa_release_mbid'] . '/front-250' : null,
                    'score' => 0,
                    'seeds' => [],
                ];

                // Normalise each source so popular recordings do not outweigh other favourites.
                $candidates[$recordingId]['score'] += $seed['weight'] * $recording['score'] / $highestScore;
                $candidates[$recordingId]['seeds'][] = $seed['title'] . ' — ' . $seed['artist'];
            }
        }

        if (! $candidates && $error) {
            throw $error;
        }

        return collect($candidates)->sortByDesc('score')->values()->all();
    }

    public function getSpotifyId(string $recordingId): ?string
    {
        $recordings = $this->get('https://labs.api.listenbrainz.org/spotify-id-from-mbid/json', [
            'recording_mbid' => $recordingId,
        ]);
        $spotifyId = collect($recordings)->firstWhere('recording_mbid', $recordingId)['spotify_track_ids'][0] ?? null;

        return is_string($spotifyId) && preg_match('/^[A-Za-z0-9]{22}$/', $spotifyId) ? $spotifyId : null;
    }

    private function get(string $url, array $query): array
    {
        $cacheKey = 'music-discovery:' . hash('sha256', $url . json_encode($query));

        return Cache::remember($cacheKey, now()->addHour(), fn (): array => $this->request($url, $query));
    }

    private function request(string $url, array $query): array
    {
        $host = parse_url($url, PHP_URL_HOST);

        // Both services ask clients to leave at least one second between requests.
        return Cache::lock('music-discovery-request:' . $host, 30)->block(20, function () use ($url, $query, $host): array {
            $delay = 1 - (microtime(true) - Cache::get('music-discovery-last-request:' . $host, 0));

            if ($delay > 0) {
                usleep((int) ceil($delay * 1000000));
            }

            Cache::put('music-discovery-last-request:' . $host, microtime(true), 60);

            $response = Http::withUserAgent('VentonFM/0.1 (https://github.com/bartvantuijn/ventonfm)')
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(8)
                ->get($url, $query)
                ->throw();
            $data = $response->json();

            if (! is_array($data)) {
                throw new RequestException($response);
            }

            return $data;
        });
    }
}
