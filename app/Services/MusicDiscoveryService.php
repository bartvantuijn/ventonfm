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
                'cover_url' => $this->coverUrl($recording['releases'][0]['id'] ?? null),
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
        $excluded = array_filter(array_merge($excluded, array_column($seeds, 'recording_mbid')));
        $seedCounts = [];

        foreach ($seeds as $seed) {
            try {
                $recordings = empty($seed['recording_mbid']) ? [] : $this->get('https://labs.api.listenbrainz.org/similar-recordings/json', [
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
                    'cover_url' => $this->coverUrl($recording['caa_release_mbid'] ?? null),
                    'score' => 0,
                    'seeds' => [],
                ];

                // Normalise each source so popular recordings do not outweigh other favourites.
                $candidates[$recordingId]['score'] += $seed['weight'] * $recording['score'] / $highestScore;
                $label = $seed['title'] . ' — ' . $seed['artist'];
                $candidates[$recordingId]['seeds'][] = $label;
                $seedCounts[$label] = ($seedCounts[$label] ?? 0) + 1;
            }
        }

        // Supplement sparse recording matches with related artists, keeping direct matches stronger.
        $fallbackSeeds = collect($seeds)->filter(fn (array $seed): bool => ($seedCounts[$seed['title'] . ' — ' . $seed['artist']] ?? 0) < 10)
            ->sortBy(fn (array $seed): int => $seedCounts[$seed['title'] . ' — ' . $seed['artist']] ?? 0)
            ->unique(fn (array $seed): string => mb_strtolower($seed['artist']));
        $fallbackCount = 0;

        foreach ($fallbackSeeds as $seed) {
            try {
                $related = array_diff_key($this->getArtistRecommendations($seed), array_fill_keys($excluded, true));

                if ($related) {
                    $fallbackCount++;
                }

                foreach ($related as $recordingId => $track) {
                    $candidates[$recordingId] ??= [...$track, 'score' => 0, 'seeds' => []];
                    $label = $seed['title'] . ' — ' . $seed['artist'];

                    if (! in_array($label, $candidates[$recordingId]['seeds'], true)) {
                        $candidates[$recordingId]['score'] += 0.15 * $seed['weight'];
                        $candidates[$recordingId]['seeds'][] = $label;
                    }
                }
            } catch (ConnectionException | RequestException | LockTimeoutException $exception) {
                $error = $exception;
            }

            if ($fallbackCount === 3) {
                break;
            }
        }

        if (! $candidates && $error) {
            throw $error;
        }

        return collect($candidates)->sortByDesc('score')->values()->all();
    }

    public function getSimilarTracks(array $seed): array
    {
        $recordingId = $seed['recording_mbid'] ?? null;

        if (! Str::isUuid($recordingId ?? '')) {
            return [];
        }

        $recordings = $this->get('https://labs.api.listenbrainz.org/similar-recordings/json', [
            'recording_mbids' => $recordingId,
            'algorithm' => 'session_based_days_7500_session_300_contribution_5_threshold_15_limit_50_skip_30_top_n_listeners_1000',
        ]);

        return collect($recordings)->sortByDesc('score')->unique('recording_mbid')->filter(function (array $recording) use ($recordingId): bool {
            return Str::isUuid($recording['recording_mbid'] ?? '')
                && $recording['recording_mbid'] !== $recordingId
                && filled($recording['recording_name'] ?? null)
                && filled($recording['artist_credit_name'] ?? null);
        })->map(fn (array $recording): array => [
            'recording_mbid' => $recording['recording_mbid'],
            'artist_mbid' => $recording['artist_credit_mbids'][0] ?? null,
            'title' => $recording['recording_name'],
            'artist' => $recording['artist_credit_name'],
            'cover_url' => $this->coverUrl($recording['caa_release_mbid'] ?? null),
        ])->take(10)->values()->all();
    }

    public function getSpotifyId(string $recordingId): ?string
    {
        $recordings = $this->get('https://labs.api.listenbrainz.org/spotify-id-from-mbid/json', [
            'recording_mbid' => $recordingId,
        ]);
        $spotifyId = collect($recordings)->firstWhere('recording_mbid', $recordingId)['spotify_track_ids'][0] ?? null;

        return is_string($spotifyId) && preg_match('/^[A-Za-z0-9]{22}$/', $spotifyId) ? $spotifyId : null;
    }

    public function getRecordings(array $recordingIds): array
    {
        $recordings = [];

        foreach (array_chunk(array_values(array_unique($recordingIds)), 25) as $batch) {
            $metadata = $this->get('https://api.listenbrainz.org/1/metadata/recording/', [
                'recording_mbids' => implode(',', $batch),
                'inc' => 'artist release',
            ]);

            foreach ($metadata as $id => $recording) {
                if (! Str::isUuid($id) || empty($recording['recording']['name']) || empty($recording['artist']['name'])) {
                    continue;
                }

                $recordings[$id] = [
                    'recording_mbid' => $id,
                    'artist_mbid' => $recording['artist']['artists'][0]['artist_mbid'] ?? null,
                    'title' => $recording['recording']['name'],
                    'artist' => $recording['artist']['name'],
                    'primary_artist' => $recording['artist']['artists'][0]['name'] ?? $recording['artist']['name'],
                    'cover_url' => $this->coverUrl($recording['release']['caa_release_mbid'] ?? null),
                ];
            }
        }

        return $recordings;
    }

    private function getArtistRecommendations(array $seed): array
    {
        $artistId = $seed['artist_mbid'] ?? null;

        if (! $artistId) {
            $artists = $this->get('https://musicbrainz.org/ws/2/artist/', [
                'query' => 'artist:"' . addcslashes($seed['artist'], '\\"') . '"',
                'fmt' => 'json',
                'limit' => 5,
            ]);
            $artistId = collect($artists['artists'] ?? [])->first(fn (array $artist): bool => mb_strtolower($artist['name']) === mb_strtolower($seed['artist'])
                || collect($artist['aliases'] ?? [])->contains(fn (array $alias): bool => mb_strtolower($alias['name']) === mb_strtolower($seed['artist'])))['id'] ?? null;
        }

        if (! $artistId) {
            return [];
        }

        $radio = $this->get('https://api.listenbrainz.org/1/lb-radio/artist/' . $artistId, [
            'mode' => 'medium',
            'max_similar_artists' => 8,
            'max_recordings_per_artist' => 6,
            'pop_begin' => 0,
            'pop_end' => 80,
        ]);
        $recordingIds = collect($radio)->flatten(1)->pluck('recording_mbid')->filter()->unique()->take(40)->all();

        return $this->getRecordings($recordingIds);
    }

    private function coverUrl(?string $releaseId): ?string
    {
        return Str::isUuid($releaseId ?? '') ? 'https://coverartarchive.org/release/' . $releaseId . '/front-250' : null;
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
