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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class DiscoveryController extends Controller
{
    public function index(Request $request, MusicDiscoveryService $music, SpotifyService $spotify): View | string
    {
        $pool = Cache::get('discovery.pool');
        $fragment = $request->ajax() && ! $request->header('X-VentonFM-Navigation');

        // Open the page before fetching a new batch from external services.
        if (! $pool && ! $fragment && ! $request->boolean('load')) {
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
        $suggestions = collect($tracks)->filter(function (array $track) use ($knownTracks, $skipped, $historyKeys): bool {
            $trackKey = TrackFeedback::getTrackKey($track['title'], $track['artist']);

            $historyKey = TrackFeedback::getTrackKey($track['title'], $track['primary_artist'] ?? $track['artist']);

            if (in_array($trackKey, $skipped, true) || in_array($historyKey, $historyKeys, true)) {
                return false;
            }

            return ! $knownTracks->contains(fn (array $knownTrack): bool => $knownTrack['title'] === mb_strtolower($track['title'])
                && $knownTrack['artist'] !== '' && str_contains(mb_strtolower($track['artist']), $knownTrack['artist']));
        });

        // Alternate starting tracks so one well-covered favourite cannot fill the whole list.
        $suggestions = $suggestions->unique(fn (array $track): string => TrackFeedback::getTrackKey($track['title'], $track['artist']))->values();
        $seedNames = $suggestions->pluck('seeds')->flatten()->unique();
        $selected = collect();
        $artistCounts = [];
        $seedCounts = [];

        while ($selected->count() < 10) {
            $previousCount = $selected->count();

            foreach ($seedNames as $seed) {
                $track = $suggestions->first(fn (array $track): bool => in_array($seed, $track['seeds'], true)
                    && ! $selected->contains('recording_mbid', $track['recording_mbid'])
                    && ($artistCounts[mb_strtolower($track['primary_artist'] ?? $track['artist'])] ?? 0) < 2
                    && ($seedCounts[$seed] ?? 0) < 3);

                if ($track) {
                    $selected->push([...$track, 'inspired_by' => $seed]);
                    $artist = mb_strtolower($track['primary_artist'] ?? $track['artist']);
                    $artistCounts[$artist] = ($artistCounts[$artist] ?? 0) + 1;
                    $seedCounts[$seed] = ($seedCounts[$seed] ?? 0) + 1;
                }

                if ($selected->count() === 10) {
                    break;
                }
            }

            if ($selected->count() === $previousCount) {
                break;
            }
        }

        $suggestions = $selected;

        // Refill an exhausted cached batch once.
        if ($suggestions->isEmpty() && $wasCached && $tracks) {
            Cache::forget('discovery.pool');

            return $this->index($request, $music, $spotify);
        }

        $view = view('discovery', [
            'tracks' => $suggestions,
            'liked' => $liked,
            'error' => $error,
            'hasSeeds' => $pool['has_seeds'],
            'connected' => $connected,
        ]);

        return $fragment ? $view->fragment('suggestions') : $view;
    }

    public function similar(Request $request, MusicDiscoveryService $music): View
    {
        $track = $request->validate([
            'recording_mbid' => ['nullable', 'uuid', 'required_without_all:title,artist'],
            'title' => ['nullable', 'string', 'max:2000', 'required_without:recording_mbid'],
            'artist' => ['nullable', 'string', 'max:2000', 'required_without:recording_mbid'],
        ]);

        $similarError = false;
        $unmatched = false;

        try {
            if (empty($track['recording_mbid'])) {
                $recording = $music->findRecording($track['title'], $track['artist']);
                $unmatched = empty($recording['recording_mbid']);
                $track = [...$track, ...($recording ?? [])];
            }

            $tracks = ! $unmatched && filled($track['recording_mbid'] ?? null)
                ? collect($music->getSimilarTracks($track))
                : collect();
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            $tracks = collect();
            $similarError = true;
        }

        return view('discovery', [
            'similarTrack' => $track,
            'tracks' => $tracks,
            'similarError' => $similarError,
            'unmatched' => $unmatched,
            'liked' => TrackFeedback::where('feedback', 'liked')->latest('updated_at')->get(),
            'error' => null,
        ]);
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

        // Enrich existing likes in a batch; missing artwork must not prevent listening.
        $recordingIds = $liked->whereNull('cover_url')->pluck('recording_mbid')->filter()->take(20)->all();

        if ($recordingIds) {
            try {
                $metadata = $music->getRecordings($recordingIds);

                foreach ($liked as $track) {
                    $cover = $metadata[$track->recording_mbid]['cover_url'] ?? null;

                    if (! $track->cover_url && $cover) {
                        $track->timestamps = false;
                        $track->update(['cover_url' => $cover]);
                    }
                }
            } catch (ConnectionException | RequestException | LockTimeoutException) {
                // Artwork is optional; the library remains usable when its source is unavailable.
            }
        }

        return view('likes', [
            'results' => $results,
            'liked' => $liked,
            'error' => $error,
        ]);
    }

    public function feedback(Request $request): RedirectResponse | JsonResponse
    {
        $validated = $request->validate([
            'recording_mbid' => ['nullable', 'uuid', 'required_without:spotify_id'],
            'spotify_id' => ['nullable', 'regex:/^[A-Za-z0-9]{22}$/', 'required_without:recording_mbid'],
            'artist_mbid' => ['nullable', 'uuid'],
            'cover_url' => ['nullable', 'url:https', 'max:2048'],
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

        $status = match ($validated['feedback']) {
            'liked' => 'Added to your likes. This track will help shape your next suggestions.',
            'disliked' => 'Feedback saved. This recording will not be suggested again.',
            'remove' => 'Removed from your likes.',
            default => 'Skipped for now.',
        };

        return $request->ajax() ? response()->json(['status' => $status]) : back()->with('status', $status);
    }

    protected function buildSuggestions(Collection $feedback, MusicDiscoveryService $music, SpotifyService $spotify): array
    {
        $startingTracks = $feedback->where('feedback', 'liked')->map(fn (TrackFeedback $track): array => [
            'title' => $track->title,
            'artist' => $track->artist,
            'recording_mbid' => $track->recording_mbid,
            'weight' => 2,
        ])->toBase();
        $spotifyTracks = collect();
        $historyTracks = ListeningEvent::getStartingTracks();
        $known = [];
        $error = null;

        // Reuse recent Spotify tracks while feedback filters the prepared batch.
        try {
            if ($spotify->isConnected()) {
                $listening = Cache::get('discovery.spotify');

                if (! isset($listening['tracks']) || $listening['expires_at'] < now()->timestamp) {
                    $top = $spotify->get('me/top/tracks', ['limit' => 10, 'time_range' => 'medium_term'])->json('items', []);
                    $saved = $spotify->get('me/tracks', ['limit' => 10])->json('items', []);
                    $recent = $spotify->get('me/player/recently-played', ['limit' => 10])->json('items', []);
                    $tracks = collect([...$top, ...array_column($saved, 'track'), ...array_column($recent, 'track')])->filter();
                    $listening = [
                        'tracks' => $tracks->map(fn (array $track): array => [
                            'title' => $track['name'],
                            'artist' => $track['artists'][0]['name'] ?? '',
                            'recording_mbid' => null,
                            'weight' => 1,
                        ])->unique(fn (array $track): string => TrackFeedback::getTrackKey($track['title'], $track['artist']))->values()->all(),
                        'expires_at' => now()->addMinutes(10)->timestamp,
                    ];
                    Cache::put('discovery.spotify', $listening, now()->addMinutes(10));
                }

                $spotifyTracks = collect($listening['tracks']);
                $known = collect($listening['tracks'])->map(fn (array $track): array => [
                    'title' => mb_strtolower($track['title']),
                    'artist' => mb_strtolower($track['artist']),
                ])->all();
            }
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            $error = 'Spotify starting points could not be loaded. Your likes and imported history can still be used.';
        }

        // Keep room for history, explicit likes and Spotify, with the strongest tracks from each first.
        $startingTracks = collect([$historyTracks, $startingTracks, $spotifyTracks])
            ->flatMap(fn (Collection $tracks): Collection => $tracks->values()->map(fn (array $track, int $rank): array => [...$track, 'rank' => $rank]))
            ->groupBy(fn (array $track): string => TrackFeedback::getTrackKey($track['title'], $track['artist']))
            ->map(fn (Collection $tracks): array => [
                ...$tracks->first(),
                'recording_mbid' => $tracks->pluck('recording_mbid')->filter()->first(),
                'weight' => $tracks->sum('weight'),
                'rank' => $tracks->min('rank'),
            ])
            ->sortBy('rank');
        $artistCounts = [];
        $startingTracks = $startingTracks->filter(function (array $track) use (&$artistCounts): bool {
            $artist = mb_strtolower($track['artist']);
            $artistCounts[$artist] = ($artistCounts[$artist] ?? 0) + 1;

            return $artistCounts[$artist] <= 2;
        })->take(12);
        $seeds = [];

        foreach ($startingTracks as $track) {
            try {
                $recordingId = $track['recording_mbid'] ?? $music->findRecording($track['title'], $track['artist'])['recording_mbid'] ?? null;

                unset($track['rank']);
                $seeds[] = [...$track, 'recording_mbid' => $recordingId];
            } catch (ConnectionException | RequestException | LockTimeoutException) {
                $error = 'Some favourite tracks could not be matched. Other starting points can still be used.';
            }
        }

        $tracks = [];

        try {
            if ($seeds) {
                $tracks = $music->getRecommendations($seeds, $feedback->pluck('recording_mbid')->filter()->values()->all());
            }
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            $error = 'Music suggestions could not be loaded. Please try again in a moment.';
        }

        return [
            'tracks' => $tracks,
            'known' => $known,
            'has_seeds' => $startingTracks->isNotEmpty(),
            'error' => $error,
        ];
    }
}
