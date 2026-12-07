<?php

namespace App\Http\Controllers;

use App\Services\MusicDiscoveryService;
use App\Services\SpotifyService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpotifyPlaybackController extends Controller
{
    public function token(SpotifyService $spotify): JsonResponse
    {
        try {
            return response()->json(['access_token' => $spotify->playbackToken()])
                ->header('Cache-Control', 'no-store, private');
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            return response()->json(['message' => 'Spotify could not authorise playback. Enable playback again.'], 503);
        }
    }

    public function play(Request $request, SpotifyService $spotify, MusicDiscoveryService $music): JsonResponse
    {
        abort_unless($spotify->hasPlaybackAccess(), 403, 'Enable Spotify playback in this browser first.');
        $validated = $request->validate([
            'recording_mbid' => ['required_without:spotify_id', 'nullable', 'uuid'],
            'spotify_id' => ['required_without:recording_mbid', 'nullable', 'regex:/^[A-Za-z0-9]{22}$/'],
            'title' => ['nullable', 'string', 'max:2000'],
            'artist' => ['nullable', 'string', 'max:2000'],
            'device_id' => ['required', 'string', 'max:100'],
        ]);

        try {
            $spotifyId = $validated['spotify_id'] ?? null;
            $canSearch = filled($validated['title'] ?? null) && filled($validated['artist'] ?? null);

            if (! $spotifyId) {
                try {
                    $spotifyId = $music->getSpotifyId($validated['recording_mbid']);
                } catch (ConnectionException | RequestException | LockTimeoutException $exception) {
                    if (! $canSearch) {
                        throw $exception;
                    }
                }
            }

            // Search Spotify when the recording mapping is missing or unavailable.
            if (! $spotifyId && $canSearch) {
                $spotifyId = $spotify->findTrackId($validated['title'], $validated['artist']);
            }

            if (! $spotifyId) {
                return response()->json(['message' => 'This recording could not be found on Spotify. Try the Spotify link.'], 404);
            }

            $spotify->play($spotifyId, $validated['device_id']);

            return response()->json(['spotify_id' => $spotifyId]);
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            return response()->json(['message' => 'Spotify could not play this track. Check your Premium account and try again.'], 503);
        }
    }
}
