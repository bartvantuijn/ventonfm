<?php

namespace App\Http\Controllers;

use App\Services\SpotifyService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SpotifyController extends Controller
{
    public function connect(SpotifyService $spotify): RedirectResponse
    {
        if (! $spotify->isConfigured()) {
            return to_route('dashboard')->with('error', 'Add your Spotify Client ID and encryption key to .env first. See the README for setup instructions.');
        }

        return redirect()->away($spotify->authorizationUrl());
    }

    public function callback(Request $request, SpotifyService $spotify): RedirectResponse
    {
        $oauth = $request->session()->pull('spotify_oauth');
        $state = $request->query('state');

        if (! $oauth || ! is_string($state) || ! hash_equals($oauth['state'], $state) || $oauth['expires_at'] < now()->timestamp) {
            return to_route('dashboard')->with('error', 'This connection request has expired or is invalid. Please connect Spotify again.');
        }

        if ($request->has('error')) {
            return to_route('dashboard')->with('error', 'Spotify was not connected. You can try again when you are ready.');
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            return to_route('dashboard')->with('error', 'Spotify did not return an authorization code. Please try again.');
        }

        try {
            $spotify->connect($code, $oauth['verifier']);
        } catch (ConnectionException | RequestException) {
            return to_route('dashboard')->with('error', 'Could not complete the Spotify connection. Check your Spotify app settings and try again.');
        }

        return to_route('dashboard')->with('status', 'Spotify connected. You can now explore your listening data.');
    }

    public function disconnect(Request $request, SpotifyService $spotify): RedirectResponse
    {
        $spotify->disconnect();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('dashboard')->with('status', 'Spotify disconnected. Your saved connection has been removed.');
    }
}
