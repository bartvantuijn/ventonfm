<?php

namespace Tests\Feature;

use App\Models\SpotifyConnection;
use App\Models\TrackFeedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SpotifyDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.spotify.client_id' => 'test-client']);
    }

    public function test_disconnected_visitors_do_not_make_spotify_requests(): void
    {
        $this->get('/')->assertOk()->assertSee('Connect Spotify');

        Http::assertNothingSent();
    }

    #[DataProvider('sections')]
    public function test_it_displays_each_supported_data_shape(string $section, string $endpoint, array $item): void
    {
        Http::fake([
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Test listener']),
            'api.spotify.com/v1/' . $endpoint . '*' => Http::response(['items' => [$item]]),
        ]);

        $this->withSession(['spotify' => $this->tokens()])
            ->get('/?section=' . $section . '&range=short_term')
            ->assertOk()
            ->assertSee('Test listener')
            ->assertSee('Example music')
            ->assertDontSee('private-access')
            ->assertDontSee('private-refresh');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), $endpoint)
            && $request->hasHeader('Authorization', 'Bearer private-access')
            && $request['limit'] == 20
            && (! str_starts_with($section, 'top-') || $request['time_range'] === 'short_term'));
        Http::assertSentCount(2);
    }

    public static function sections(): array
    {
        $track = ['name' => 'Example music', 'artists' => [['name' => 'Test artist']], 'album' => ['name' => 'Test album']];

        return [
            'top tracks' => ['top-tracks', 'me/top/tracks', $track],
            'top artists' => ['top-artists', 'me/top/artists', ['name' => 'Example music']],
            'recent tracks' => ['recent', 'me/player/recently-played', ['track' => $track, 'played_at' => '2026-12-01T10:00:00Z']],
            'saved tracks' => ['saved', 'me/tracks', ['track' => $track, 'added_at' => '2026-11-01T10:00:00Z']],
            'playlists' => ['playlists', 'me/playlists', ['name' => 'Example music', 'owner' => ['display_name' => 'Test listener']]],
        ];
    }

    public function test_it_refreshes_expired_tokens_and_preserves_an_unrotated_refresh_token(): void
    {
        Http::fake([
            'accounts.spotify.com/api/token' => Http::response(['access_token' => 'new-access', 'expires_in' => 3600]),
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Test listener']),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => []]),
        ]);

        $this->withSession(['spotify' => [...$this->tokens(), 'expires_at' => now()->subMinute()->timestamp]])
            ->get('/')
            ->assertOk();

        $this->assertSame('new-access', SpotifyConnection::find(1)->access_token);
        $this->assertSame('private-refresh', SpotifyConnection::find(1)->refresh_token);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://accounts.spotify.com/api/token'
            && $request['refresh_token'] === 'private-refresh');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.spotify.com/v1/me'
            && $request->hasHeader('Authorization', 'Bearer new-access'));
    }

    public function test_track_rows_show_the_shared_library_heart_state(): void
    {
        $track = ['id' => str_repeat('a', 22), 'name' => 'My favourite', 'artists' => [['name' => 'Example artist']]];
        TrackFeedback::create(['track_key' => TrackFeedback::getTrackKey('My favourite', 'Example artist'), 'spotify_id' => $track['id'], 'title' => 'My favourite', 'artist' => 'Example artist', 'feedback' => 'liked']);
        Http::fake([
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Test listener']),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [$track]]),
        ]);

        $this->withSession(['spotify' => $this->tokens()])->get('/')->assertOk()->assertSee('Unlike My favourite')->assertSee('aria-pressed="true"', false);
    }

    public function test_it_retries_an_unauthorized_request_once_after_refresh(): void
    {
        Http::fake([
            'api.spotify.com/v1/me' => Http::sequence()->push([], 401)->push(['display_name' => 'Test listener']),
            'accounts.spotify.com/api/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => []]),
        ]);

        $this->withSession(['spotify' => $this->tokens()])
            ->get('/')
            ->assertOk()
            ->assertSee('Test listener');

        $this->assertSame('new-refresh', SpotifyConnection::find(1)->refresh_token);
        Http::assertSentCount(4);
    }

    public function test_a_revoked_refresh_token_requires_reconnecting(): void
    {
        Http::fake(['accounts.spotify.com/api/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->withSession(['spotify' => [...$this->tokens(), 'expires_at' => 0]])
            ->get('/')
            ->assertOk()
            ->assertSee('Please reconnect')
            ->assertSee('Connect Spotify')
            ->assertSessionMissing('spotify');

        Http::assertSentCount(1);
    }

    #[DataProvider('apiErrors')]
    public function test_it_handles_api_failures_without_exposing_upstream_data(int $status, string $message): void
    {
        Http::fake(['api.spotify.com/*' => Http::response(['error' => ['message' => 'sensitive-upstream-detail']], $status)]);

        $this->withSession(['spotify' => $this->tokens()])
            ->get('/')
            ->assertOk()
            ->assertSee($message)
            ->assertDontSee('sensitive-upstream-detail');
    }

    public static function apiErrors(): array
    {
        return [
            [403, 'Spotify denied access'],
            [429, 'request or quota limit'],
            [500, 'Spotify could not load'],
        ];
    }

    public function test_it_handles_a_network_failure(): void
    {
        Http::fake(['api.spotify.com/*' => Http::failedConnection()]);

        $this->withSession(['spotify' => $this->tokens()])
            ->get('/')
            ->assertOk()
            ->assertSee('Spotify could not be reached');
    }

    public function test_the_installation_connection_survives_a_new_session(): void
    {
        $tokens = $this->tokens();
        SpotifyConnection::create([...$tokens, 'id' => 1, 'expires_at' => now()->addHour()]);
        Http::fake([
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Test listener']),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => []]),
        ]);
        $this->flushSession();
        $this->get('/')->assertOk()->assertSee('Disconnect Spotify');
    }

    private function tokens(): array
    {
        return [
            'access_token' => 'private-access',
            'refresh_token' => 'private-refresh',
            'expires_at' => now()->addHour()->timestamp,
        ];
    }
}
