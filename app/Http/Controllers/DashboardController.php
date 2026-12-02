<?php

namespace App\Http\Controllers;

use App\Models\TrackFeedback;
use App\Services\SpotifyService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SpotifyService $spotify): View
    {
        $sections = [
            'top-tracks' => [
                'label' => 'Top tracks',
                'path' => 'me/top/tracks',
            ],
            'top-artists' => [
                'label' => 'Top artists',
                'path' => 'me/top/artists',
            ],
            'recent' => [
                'label' => 'Recently played',
                'path' => 'me/player/recently-played',
            ],
            'saved' => [
                'label' => 'Saved tracks',
                'path' => 'me/tracks',
            ],
            'playlists' => [
                'label' => 'Playlists',
                'path' => 'me/playlists',
            ],
        ];
        $ranges = [
            'short_term' => 'Last 4 weeks',
            'medium_term' => 'Last 6 months',
            'long_term' => 'Last year',
        ];

        $validated = $request->validate([
            'section' => ['sometimes', 'string', 'in:' . implode(',', array_keys($sections))],
            'range' => ['sometimes', 'string', 'in:' . implode(',', array_keys($ranges))],
        ]);
        $section = $validated['section'] ?? 'top-tracks';
        $range = $validated['range'] ?? 'medium_term';
        $profile = null;
        $items = [];
        $error = null;

        if ($spotify->isConnected()) {
            try {
                $profile = $spotify->get('me')->json();
                $items = $spotify->get($sections[$section]['path'], [
                    'limit' => 20,
                    ...(str_starts_with($section, 'top-') ? ['time_range' => $range] : []),
                ])->json('items', []);
            } catch (ConnectionException | LockTimeoutException) {
                $error = 'Spotify could not be reached. Please try again in a moment.';
            } catch (RequestException $exception) {
                $error = match ($exception->response->status()) {
                    401 => 'Your Spotify connection has expired. Please reconnect.',
                    403 => 'Spotify denied access. Check that your account is on the app allowlist and the app owner has Premium.',
                    429 => 'Spotify has reached its request or quota limit. Please try again later.',
                    default => $spotify->isConnected()
                        ? 'Spotify could not load this data. Please try again later.'
                        : 'Your Spotify connection has expired. Please reconnect.',
                };
            }
        }

        return view('dashboard', [
            'configured' => $spotify->isConfigured(),
            'connected' => $spotify->isConnected(),
            'likedKeys' => TrackFeedback::where('feedback', 'liked')->pluck('track_key')->all(),
            'sections' => $sections,
            'ranges' => $ranges,
            'section' => $section,
            'range' => $range,
            'profile' => $profile,
            'items' => $items,
            'error' => $error,
        ]);
    }
}
