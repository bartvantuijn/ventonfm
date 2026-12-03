<?php

namespace App\Services;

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

    public function findArtist(string $name, ?string $spotifyId = null): ?array
    {
        // Prefer an existing Spotify relation to avoid matching namesakes.
        if ($spotifyId) {
            try {
                $data = $this->get('https://musicbrainz.org/ws/2/url/', [
                    'resource' => 'https://open.spotify.com/artist/' . $spotifyId,
                    'inc' => 'artist-rels',
                    'fmt' => 'json',
                ]);
                $artists = collect($data['relations'] ?? [])->pluck('artist')->filter()->unique('id');

                if ($artists->count() === 1) {
                    return $artists->first();
                }
            } catch (RequestException $exception) {
                if ($exception->response->status() !== 404) {
                    throw $exception;
                }
            }
        }

        // Fall back to an exact artist name or alias when no relation is available.
        $data = $this->get('https://musicbrainz.org/ws/2/artist/', [
            'query' => 'artist:"' . addcslashes($name, '\\"') . '" OR alias:"' . addcslashes($name, '\\"') . '"',
            'fmt' => 'json',
            'limit' => 5,
        ]);

        return collect($data['artists'] ?? [])->first(fn (array $artist): bool => mb_strtolower($artist['name']) === mb_strtolower($name)
            || collect($artist['aliases'] ?? [])->contains(fn (array $alias): bool => mb_strtolower($alias['name']) === mb_strtolower($name)));
    }

    public function getRecommendations(array $seeds, array $excluded): array
    {
        $candidates = [];

        foreach ($seeds as $startingArtist) {
            $recordingsByArtist = $this->get('https://api.listenbrainz.org/1/lb-radio/artist/' . $startingArtist['id'], [
                'mode' => 'medium',
                'max_similar_artists' => 4,
                'max_recordings_per_artist' => 4,
                'pop_begin' => 0,
                'pop_end' => 100,
            ]);

            foreach ($recordingsByArtist as $recordings) {
                foreach ($recordings as $recording) {
                    $recordingId = $recording['recording_mbid'];

                    if (in_array($recordingId, $excluded, true)) {
                        continue;
                    }

                    $candidates[$recordingId] ??= [
                        'score' => 0,
                        'seeds' => [],
                    ];

                    // Count each starting artist once when a recording appears more than once.
                    if (! in_array($startingArtist['name'], $candidates[$recordingId]['seeds'], true)) {
                        $candidates[$recordingId]['score'] += $startingArtist['weight'];
                        $candidates[$recordingId]['seeds'][] = $startingArtist['name'];
                    }
                }
            }
        }

        $candidates = collect($candidates)->sortByDesc('score')->take(30);

        if ($candidates->isEmpty()) {
            return [];
        }

        // Resolve titles and artists for the strongest candidates in one request.
        $metadata = $this->get('https://api.listenbrainz.org/1/metadata/recording/', [
            'recording_mbids' => $candidates->keys()->implode(','),
            'inc' => 'artist',
        ]);

        return $candidates->map(function (array $candidate, string $recordingId) use ($metadata): ?array {
            $recording = $metadata[$recordingId] ?? [];
            $artistId = $recording['artist']['artists'][0]['artist_mbid'] ?? null;

            if (! Str::isUuid($artistId ?? '') || empty($recording['recording']['name'])) {
                return null;
            }

            return [
                'recording_mbid' => $recordingId,
                'artist_mbid' => $artistId,
                'title' => $recording['recording']['name'],
                'artist' => $recording['artist']['name'],
                'primary_artist' => $recording['artist']['artists'][0]['name'] ?? $recording['artist']['name'],
                'seeds' => $candidate['seeds'],
            ];
        })->filter()->values()->all();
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
