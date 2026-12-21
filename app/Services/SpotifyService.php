<?php

namespace App\Services;

use App\Models\SpotifyConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class SpotifyService
{
    private const PLAYBACK_COOKIE = 'spotify_playback';

    public function isConfigured(): bool
    {
        return filled(config('services.spotify.client_id')) && SpotifyConnection::hasEncryptionKey();
    }

    public function isConnected(): bool
    {
        return $this->isConfigured() && filled($this->getConnection()?->access_token);
    }

    public function authorizationUrl(bool $playback = false): string
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        // Keep the PKCE verifier in the browser session until the callback.
        Session::put('spotify_oauth', [
            'state' => $state,
            'verifier' => $verifier,
            'expires_at' => now()->addMinutes(10)->timestamp,
            'playback' => $playback,
        ]);

        return 'https://accounts.spotify.com/authorize?' . http_build_query([
            'client_id' => config('services.spotify.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('services.spotify.redirect_uri'),
            'scope' => 'user-top-read user-read-recently-played user-library-read playlist-read-private playlist-read-collaborative'
                . ($playback ? ' streaming user-read-email user-read-private user-modify-playback-state' : ''),
            'state' => $state,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
    }

    public function connect(string $code, string $verifier, bool $playback = false): void
    {
        $response = $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.spotify.redirect_uri'),
            'code_verifier' => $verifier,
        ])->throw();

        $this->storeTokens($response);

        // Bind playback access to this consent and browser, independently of shared listening data.
        $scopes = explode(' ', $response->json('scope', ''));
        $key = $playback && ! array_diff(['streaming', 'user-read-email', 'user-read-private', 'user-modify-playback-state'], $scopes) ? Str::random(40) : null;
        $this->getConnection()->update(['playback_key' => $key]);
        Session::put('spotify_playback', $key);

        if ($key) {
            // Remember this browser for 30 days; disconnecting or reconnecting revokes it.
            Cookie::queue(self::PLAYBACK_COOKIE, $key, 60 * 24 * 30);
        }

        Cache::forget('discovery.pool');
        Cache::forget('discovery.spotify');
        Session::regenerate();
    }

    public function disconnect(): void
    {
        // Retain the row so an old browser session cannot restore this connection.
        SpotifyConnection::updateOrCreate(['id' => 1], [
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'playback_key' => null,
        ]);
        Session::forget(['spotify', 'spotify_playback']);
        Cookie::queue(Cookie::forget(self::PLAYBACK_COOKIE));
        Cache::forget('discovery.pool');
        Cache::forget('discovery.spotify');
    }

    public function get(string $path, array $query = []): Response
    {
        if (! $this->getConnection()?->expires_at?->isFuture()) {
            $this->refresh();
        }

        $accessToken = $this->getConnection()?->access_token;
        $response = $this->request($path, $query);

        if ($response->unauthorized()) {
            $this->refresh($accessToken);
            $response = $this->request($path, $query);
        }

        if ($response->unauthorized()) {
            $this->disconnect();
        }

        return $response->throw();
    }

    public function findTrackId(string $title, string $artist): ?string
    {
        $title = Str::squish($title);
        $artist = Str::squish($artist);
        $cacheKey = 'spotify-track-match:' . hash('sha256', mb_strtolower($artist . '|' . $title));

        return Cache::remember($cacheKey, now()->addDay(), function () use ($title, $artist): ?string {
            $tracks = $this->get('search', [
                'q' => $artist . ' ' . $title,
                'type' => 'track',
                'limit' => 5,
            ])->json('tracks.items', []);

            return collect($tracks)->first(fn (array $track): bool => ($track['is_playable'] ?? true)
                && (! isset($track['duration_ms']) || (is_int($track['duration_ms']) && $track['duration_ms'] >= 30000))
                && mb_strtolower(Str::squish($track['name'] ?? '')) === mb_strtolower($title)
                && collect($track['artists'] ?? [])->contains(fn (array $credit): bool => mb_strtolower(Str::squish($credit['name'])) === mb_strtolower($artist)))['id'] ?? null;
        });
    }

    public function hasPlaybackAccess(): bool
    {
        $key = Session::get('spotify_playback') ?: request()->cookie(self::PLAYBACK_COOKIE);

        return is_string($key) && filled($key) && $this->isConnected()
            && hash_equals($this->getConnection()->playback_key ?? '', $key);
    }

    public function playbackToken(): string
    {
        abort_unless($this->hasPlaybackAccess(), 403, 'Enable Spotify playback in this browser first.');

        if (! $this->getConnection()->expires_at?->isFuture()) {
            $this->refresh();
        }

        // A refresh or a new connection may have invalidated this browser's consent.
        abort_unless($this->hasPlaybackAccess(), 403, 'Enable Spotify playback in this browser first.');

        return $this->getConnection()->access_token;
    }

    public function play(array $spotifyIds, string $deviceId): void
    {
        Http::withToken($this->playbackToken())
            ->timeout(15)
            ->put('https://api.spotify.com/v1/me/player/play?' . http_build_query(['device_id' => $deviceId]), [
                'uris' => collect($spotifyIds)->map(fn (string $spotifyId): string => 'spotify:track:' . $spotifyId)->all(),
            ])->throw();
    }

    private function getConnection(): ?SpotifyConnection
    {
        $connection = SpotifyConnection::find(1);

        // Adopt an existing browser connection once when upgrading.
        if (! $connection && Session::has('spotify.access_token')) {
            $tokens = Session::get('spotify');
            $connection = SpotifyConnection::firstOrCreate(['id' => 1], [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? null,
                'expires_at' => now()->setTimestamp($tokens['expires_at'] ?? 0),
            ]);
        }

        Session::forget('spotify');

        return $connection;
    }

    private function refresh(?string $failedToken = null): void
    {
        // Share one token refresh between simultaneous requests.
        Cache::lock('spotify-refresh', 30)->block(20, function () use ($failedToken): void {
            $connection = $this->getConnection();

            // Another request may already have replaced the failed token.
            if ($failedToken && $connection?->access_token !== $failedToken) {
                return;
            }

            if (! $failedToken && $connection?->expires_at?->isFuture()) {
                return;
            }

            $response = $this->requestToken([
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection?->refresh_token,
            ]);

            if ($response->json('error') === 'invalid_grant') {
                $this->disconnect();
            }

            $response->throw();
            $this->storeTokens($response);
        });
    }

    private function storeTokens(Response $response): void
    {
        // Spotify does not always return a new refresh token.
        SpotifyConnection::updateOrCreate(['id' => 1], [
            'access_token' => $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token') ?? $this->getConnection()?->refresh_token,
            'expires_at' => now()->addSeconds($response->json('expires_in') - 30),
        ]);
    }

    private function requestToken(array $data): Response
    {
        return Http::asForm()
            ->acceptJson()
            ->timeout(15)
            ->post('https://accounts.spotify.com/api/token', [
                'client_id' => config('services.spotify.client_id'),
                ...$data,
            ]);
    }

    private function request(string $path, array $query): Response
    {
        return Http::withToken($this->getConnection()?->access_token)
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.spotify.com/v1/' . $path, $query);
    }
}
