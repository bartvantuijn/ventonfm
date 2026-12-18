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
            'playlist' => ['nullable', 'array', 'max:10'],
            'playlist.*.recording_mbid' => ['nullable', 'uuid', 'required_without:playlist.*.spotify_id'],
            'playlist.*.spotify_id' => ['nullable', 'regex:/^[A-Za-z0-9]{22}$/', 'required_without:playlist.*.recording_mbid'],
            'playlist.*.title' => ['nullable', 'string', 'max:2000'],
            'playlist.*.artist' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $isPlaylist = array_key_exists('playlist', $validated);
            $playlist = $validated['playlist'] ?? [$validated];
            $spotifyIds = [];
            $unavailable = [];

            foreach ($playlist as $track) {
                $spotifyId = $track['spotify_id'] ?? null;
                $canSearch = filled($track['title'] ?? null) && filled($track['artist'] ?? null);

                if (! $spotifyId && filled($track['recording_mbid'] ?? null)) {
                    try {
                        $spotifyId = $music->getSpotifyId($track['recording_mbid']);
                    } catch (ConnectionException | RequestException | LockTimeoutException $exception) {
                        if (! $canSearch) {
                            throw $exception;
                        }
                    }
                }

                if (! $spotifyId && $canSearch) {
                    $spotifyId = $spotify->findTrackId($track['title'], $track['artist']);
                }

                if ($spotifyId) {
                    $spotifyIds[] = $spotifyId;
                } else {
                    $unavailable[] = $track['title'] ?? 'A similar track';
                }
            }

            if (! $spotifyIds) {
                if (! $isPlaylist) {
                    return response()->json(['message' => 'This recording could not be found on Spotify. Try the Spotify link.'], 404);
                }

                return response()->json(['message' => 'No playable Spotify matches were found.', 'unavailable' => $unavailable], 404);
            }

            $spotify->play($spotifyIds, $validated['device_id']);

            if (! $isPlaylist) {
                return response()->json(['spotify_id' => $spotifyIds[0]]);
            }

            return response()->json(['spotify_id' => $spotifyIds[0], 'spotify_ids' => $spotifyIds, 'unavailable' => $unavailable]);
        } catch (ConnectionException | RequestException | LockTimeoutException) {
            return response()->json(['message' => 'Spotify could not play this track. Check your Premium account and try again.'], 503);
        }
    }
}
