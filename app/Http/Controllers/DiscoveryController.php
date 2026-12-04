<?php

namespace App\Http\Controllers;

use App\Models\ListeningEvent;
use App\Models\TrackFeedback;
use App\Services\MusicDiscoveryService;
use App\Services\SpotifyService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class DiscoveryController extends Controller
{
    public function index(Request $request, MusicDiscoveryService $music, SpotifyService $spotify): View | string
    {
        $pool = Cache::get('discovery.pool');

        // Open the page before fetching a new batch from external services.
        if (! $pool && ! $request->ajax() && ! $request->boolean('load')) {
            return view('discovery', [
                'loading' => true,
                'error' => null,
            ]);
        }

        $feedback = TrackFeedback::latest('updated_at')->get();
        $liked = $feedback->where('feedback', 'liked');
        $connected = $spotify->isConnected();
        $wasCached = filled($pool);

        if (! $pool) {
            $pool = $this->buildSuggestions($feedback, $music, $spotify);
            Cache::put('discovery.pool', $pool, $pool['tracks'] ? 1800 : 60);
        }

        $tracks = $pool['tracks'];
        $error = $pool['error'];

        // Exclude reviewed tracks, known listens and skips from the prepared batch.
        $knownTracks = $feedback->toBase()->map(fn (TrackFeedback $track): array => [
            'title' => mb_strtolower($track->title),
            'artist' => mb_strtolower($track->artist),
        ])
            ->merge($pool['known']);
        $historyKeys = ListeningEvent::whereIn(
            'track_key',
            collect($tracks)->map(fn (array $track): string => TrackFeedback::getTrackKey($track['title'], $track['primary_artist'] ?? $track['artist']))
        )
            ->pluck('track_key')
            ->all();
        $skipped = $request->session()->get('discovery.skipped', []);
        $track = collect($tracks)->first(function (array $track) use ($knownTracks, $skipped, $historyKeys): bool {
            $trackKey = TrackFeedback::getTrackKey($track['title'], $track['artist']);

            $historyKey = TrackFeedback::getTrackKey($track['title'], $track['primary_artist'] ?? $track['artist']);

            if (in_array($trackKey, $skipped, true) || in_array($historyKey, $historyKeys, true)) {
                return false;
            }

            return ! $knownTracks->contains(fn (array $knownTrack): bool => $knownTrack['title'] === mb_strtolower($track['title'])
                && $knownTrack['artist'] !== '' && str_contains(mb_strtolower($track['artist']), $knownTrack['artist']));
        });

        // Refill an exhausted cached batch once.
        if (! $track && $wasCached && $tracks) {
            Cache::forget('discovery.pool');

            return $this->index($request, $music, $spotify);
        }

        $view = view('discovery', [
            'track' => $track,
            'liked' => $liked,
            'error' => $error,
            'hasSeeds' => $pool['has_seeds'],
            'connected' => $connected,
        ]);

        return $request->ajax() ? $view->fragment('suggestions') : $view;
    }

    public function play(Request $request, SpotifyService $spotify): RedirectResponse
    {
        $track = $request->validate([
            'title' => ['required', 'string', 'max:2000'],
            'artist' => ['required', 'string', 'max:2000'],
        ]);
        $searchUrl = 'https://open.spotify.com/search/' . rawurlencode($track['artist'] . ' ' . $track['title']);

        if (! $spotify->isConnected()) {
            return redirect()->away($searchUrl);
        }

        try {
            $spotifyId = $spotify->findTrackId($track['title'], $track['artist']);
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            return redirect()->away($searchUrl);
        }

        return redirect()->away($spotifyId ? 'https://open.spotify.com/track/' . $spotifyId : $searchUrl);
    }

    public function refresh(): RedirectResponse
    {
        Cache::forget('discovery.pool');
        Cache::forget('discovery.spotify');

        return to_route('discovery');
    }

    public function likes(Request $request, MusicDiscoveryService $music): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
        ]);
        $results = [];
        $error = null;

        if (filled($validated['q'] ?? null)) {
            try {
                $results = $music->searchTracks($validated['q']);
            } catch (ConnectionException | RequestException | LockTimeoutException) {
                $error = 'Track search could not be loaded. Please try again in a moment.';
            }
        }

        $liked = TrackFeedback::where('feedback', 'liked')->latest('updated_at')->get();

        return view('likes', [
            'results' => $results,
            'liked' => $liked,
            'error' => $error,
        ]);
    }

    public function feedback(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'recording_mbid' => ['nullable', 'uuid', 'required_without:spotify_id'],
            'spotify_id' => ['nullable', 'regex:/^[A-Za-z0-9]{22}$/', 'required_without:recording_mbid'],
            'artist_mbid' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:2000'],
            'artist' => ['required', 'string', 'max:2000'],
            'feedback' => ['required', 'in:liked,disliked,skipped,remove'],
        ]);
        $trackKey = TrackFeedback::getTrackKey($validated['title'], $validated['artist']);

        // Skips belong to this session; likes and rejections belong to the installation.
        if ($validated['feedback'] === 'skipped') {
            $skipped = [...$request->session()->get('discovery.skipped', []), $trackKey];
            $request->session()->put('discovery.skipped', array_slice(array_unique($skipped), -100));
        } elseif ($validated['feedback'] === 'remove') {
            TrackFeedback::where('track_key', $trackKey)->delete();
        } else {
            $attributes = array_filter($validated, fn ($value): bool => $value !== null && $value !== '');

            TrackFeedback::updateOrCreate(['track_key' => $trackKey], $attributes);
        }

        return back()->with('status', match ($validated['feedback']) {
            'liked' => 'Added to your likes. This artist will help shape your next suggestions.',
            'disliked' => 'Feedback saved. This recording will not be suggested again.',
            'remove' => 'Removed from your likes.',
            default => 'Skipped for now.',
        });
    }

    protected function buildSuggestions(Collection $feedback, MusicDiscoveryService $music, SpotifyService $spotify): array
    {
        $liked = $feedback->where('feedback', 'liked');
        $seeds = [];
        $tracks = [];
        $error = null;

        // Resolve local favourites to MusicBrainz artists.
        foreach ($liked as $track) {
            try {
                $artistId = $track->artist_mbid;

                if (! $artistId) {
                    $artist = $music->findArtist($track->artist);
                    $artistId = $artist['id'] ?? null;
                }

                if ($artistId) {
                    $seeds[$artistId] ??= [
                        'id' => $artistId,
                        'name' => $track->artist,
                        'weight' => 0,
                    ];
                    $seeds[$artistId]['weight']++;
                }
            } catch (ConnectionException | RequestException | LockTimeoutException) {
                $error = 'Some starting points could not be loaded. Your available favourites can still be used. Try again later.';
            }
        }

        // Repeated likes strengthen an artist without overwhelming listening history.
        foreach ($seeds as $artistId => $seed) {
            $seeds[$artistId]['weight'] = min(1.5, $seed['weight']);
        }

        try {
            if ($spotify->isConnected()) {
                $artists = Cache::get('discovery.spotify');

                // Reuse Spotify starting points while feedback filters the current batch.
                if (! isset($artists['artists']) || $artists['expires_at'] < now()->timestamp) {
                    $topTracks = $spotify->get('me/top/tracks', [
                        'limit' => 5,
                        'time_range' => 'medium_term',
                    ])->json('items', []);
                    $savedTracks = $spotify->get('me/tracks', ['limit' => 5])->json('items', []);
                    $recentTracks = $spotify->get('me/player/recently-played', ['limit' => 5])->json('items', []);
                    $listeningTracks = collect([...$topTracks, ...array_column($savedTracks, 'track'), ...array_column($recentTracks, 'track')])->filter();

                    $knownSpotifyTracks = $listeningTracks->map(fn (array $track): array => [
                        'title' => mb_strtolower($track['name'] ?? ''),
                        'artist' => mb_strtolower($track['artists'][0]['name'] ?? ''),
                    ])->all();
                    $startingArtists = $listeningTracks
                        ->map(fn (array $track): ?array => $track['artists'][0] ?? null)
                        ->filter()
                        ->groupBy('name')
                        ->sortByDesc(fn ($group): int => $group->count())
                        ->map(fn ($group): array => $group->first())
                        ->take(3)
                        ->values()
                        ->all();

                    $artists = [
                        'artists' => $startingArtists,
                        'known' => $knownSpotifyTracks,
                        'expires_at' => now()->addMinutes(10)->timestamp,
                    ];
                    Cache::put('discovery.spotify', $artists, now()->addMinutes(10));
                }

                foreach ($artists['artists'] as $startingArtist) {
                    try {
                        $artist = $music->findArtist($startingArtist['name'], $startingArtist['id'] ?? null);

                        if ($artist) {
                            $artistId = $artist['id'];
                            $seeds[$artistId] ??= [
                                'id' => $artistId,
                                'name' => $artist['name'],
                                'weight' => 0,
                            ];
                            $seeds[$artistId]['weight']++;
                        }
                    } catch (ConnectionException | RequestException | LockTimeoutException) {
                        $error = 'Some starting points could not be loaded. Your available favourites can still be used. Try again later.';
                    }
                }
            }
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            $error = 'Some starting points could not be loaded. Your available favourites can still be used. Try again later.';
        }

        // Add repeated listening as an implicit preference signal.
        foreach (ListeningEvent::getStartingArtists() as $startingArtist) {
            try {
                $artist = $music->findArtist($startingArtist['name']);

                if ($artist) {
                    $artistId = $artist['id'];
                    $seeds[$artistId] ??= [
                        'id' => $artistId,
                        'name' => $artist['name'],
                        'weight' => 0,
                    ];
                    $seeds[$artistId]['weight'] += $startingArtist['weight'];
                }
            } catch (ConnectionException | RequestException | LockTimeoutException) {
                $error = 'Some starting points could not be loaded. Your available favourites can still be used. Try again later.';
            }
        }

        try {
            if ($seeds) {
                // Combine all sources and use the three strongest starting artists.
                $startingArtists = collect($seeds)->sortByDesc('weight')->take(3)->all();
                $excludedRecordings = $feedback->pluck('recording_mbid')->filter()->values()->all();

                $tracks = $music->getRecommendations($startingArtists, $excludedRecordings);
            }
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            $error = 'Music suggestions could not be loaded. Please try again in a moment.';
        }

        return [
            'tracks' => $tracks,
            'known' => $artists['known'] ?? [],
            'has_seeds' => filled($seeds),
            'error' => $error,
        ];
    }
}
