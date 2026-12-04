<?php

namespace App\Services;

use App\Models\SpotifyConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class SpotifyService
{
    public function isConfigured(): bool
    {
        return filled(config('services.spotify.client_id')) && SpotifyConnection::hasEncryptionKey();
    }

    public function isConnected(): bool
    {
        return $this->isConfigured() && filled($this->getConnection()?->access_token);
    }

    public function authorizationUrl(): string
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        // Keep the PKCE verifier in the browser session until the callback.
        Session::put('spotify_oauth', [
            'state' => $state,
            'verifier' => $verifier,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return 'https://accounts.spotify.com/authorize?' . http_build_query([
            'client_id' => config('services.spotify.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('services.spotify.redirect_uri'),
            'scope' => 'user-top-read user-read-recently-played user-library-read playlist-read-private playlist-read-collaborative',
            'state' => $state,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
    }

    public function connect(string $code, string $verifier): void
    {
        $response = $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.spotify.redirect_uri'),
            'code_verifier' => $verifier,
        ])->throw();

        $this->storeTokens($response);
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
        ]);
        Session::forget('spotify');
        Cache::forget('discovery.pool');
        Cache::forget('discovery.spotify');
    }

    public function findTrackId(string $title, string $artist): ?string
    {
        $cacheKey = 'spotify-track:' . hash('sha256', mb_strtolower($artist . '|' . $title));

        return Cache::remember($cacheKey, now()->addDay(), function () use ($title, $artist): ?string {
            $tracks = $this->get('search', [
                'q' => 'track:"' . addcslashes($title, '\\"') . '" artist:"' . addcslashes($artist, '\\"') . '"',
                'type' => 'track',
                'limit' => 1,
            ])->json('tracks.items', []);

            return $tracks[0]['id'] ?? null;
        });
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
