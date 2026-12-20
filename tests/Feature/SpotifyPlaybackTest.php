<?php

namespace Tests\Feature;

use App\Models\SpotifyConnection;
use App\Services\SpotifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SpotifyPlaybackTest extends TestCase
{
    use RefreshDatabase;

    private const RECORDING = '20000000-0000-4000-8000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.spotify.client_id' => 'test-client']);
        Http::preventStrayRequests();
    }

    public function test_playback_requests_additional_scopes_only_when_enabled(): void
    {
        $response = $this->get('/spotify/connect?playback=1')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        foreach (['streaming', 'user-read-email', 'user-read-private', 'user-modify-playback-state'] as $scope) {
            $this->assertContains($scope, explode(' ', $query['scope']));
        }
        $this->assertTrue(session('spotify_oauth.playback'));
        Http::assertNothingSent();
    }

    public function test_callback_binds_granted_playback_to_the_consenting_browser(): void
    {
        Http::fake(['accounts.spotify.com/api/token' => Http::response([
            'access_token' => 'private-access',
            'refresh_token' => 'private-refresh',
            'expires_in' => 3600,
            'scope' => 'streaming user-read-email user-read-private user-modify-playback-state',
        ])]);
        $this->withSession(['spotify_oauth' => ['state' => 'state', 'verifier' => 'verifier', 'expires_at' => now()->addMinute()->timestamp, 'playback' => true]])
            ->get('/spotify/callback?state=state&code=code')->assertRedirect('/discover')->assertCookie('spotify_playback');

        $connection = SpotifyConnection::find(1);
        $this->assertNotEmpty($connection->playback_key);
        $this->assertSame($connection->playback_key, session('spotify_playback'));
        $this->assertArrayNotHasKey('playback_key', $connection->toArray());
        $this->postJson('/spotify/playback/token')->assertExactJson(['access_token' => 'private-access'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->flushSession();
        $this->postJson('/spotify/playback/token')->assertForbidden();
    }

    public function test_playback_consent_survives_a_session_expiry_in_the_same_browser(): void
    {
        $this->connection();
        $this->flushSession();

        $this->withCookie('spotify_playback', 'browser-key')
            ->withCredentials()
            ->postJson('/spotify/playback/token')
            ->assertOk()
            ->assertExactJson(['access_token' => 'private-access']);
    }

    public function test_invalid_or_unencrypted_playback_cookies_do_not_grant_access(): void
    {
        $this->connection();
        $this->withCookie('spotify_playback', 'wrong-key')->withCredentials()
            ->postJson('/spotify/playback/token')->assertForbidden();
        $this->withUnencryptedCookie('spotify_playback', 'browser-key')
            ->postJson('/spotify/playback/token')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_playback_cookies_are_revoked_by_disconnect_and_a_new_connection(): void
    {
        $connection = $this->connection();
        $this->withCookie('spotify_playback', 'browser-key')->withCredentials()
            ->postJson('/spotify/playback/token')->assertOk();

        $this->delete('/spotify/disconnect')->assertRedirect('/')->assertCookieExpired('spotify_playback');
        $this->postJson('/spotify/playback/token')->assertForbidden();

        $connection->update(['access_token' => 'new-access', 'playback_key' => 'new-browser-key']);
        $this->postJson('/spotify/playback/token')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_missing_scopes_do_not_grant_playback(): void
    {
        Http::fake(['accounts.spotify.com/api/token' => Http::response([
            'access_token' => 'private-access', 'refresh_token' => 'private-refresh', 'expires_in' => 3600, 'scope' => 'user-top-read',
        ])]);
        $this->withSession(['spotify_oauth' => ['state' => 'state', 'verifier' => 'verifier', 'expires_at' => now()->addMinute()->timestamp, 'playback' => true]])
            ->get('/spotify/callback?state=state&code=code')->assertRedirect('/discover')->assertSessionHas('error');
        $this->assertNull(SpotifyConnection::find(1)->playback_key);
        $this->postJson('/spotify/playback/token')->assertForbidden();
    }

    public function test_a_shared_connection_does_not_expose_playback_tokens_without_browser_consent(): void
    {
        $this->connection();
        foreach ([null, 'wrong-key'] as $key) {
            $this->withSession(['spotify_playback' => $key]);
            $this->postJson('/spotify/playback/token')->assertForbidden()->assertDontSee('private-access');
            $this->postJson('/spotify/playback', ['recording_mbid' => self::RECORDING, 'device_id' => 'device'])->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_expired_tokens_refresh_without_losing_playback_consent(): void
    {
        $this->connection()->update(['expires_at' => now()->subMinute()]);
        Http::fake(['accounts.spotify.com/api/token' => Http::response(['access_token' => 'renewed-access', 'expires_in' => 3600])]);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback/token')->assertOk()->assertExactJson(['access_token' => 'renewed-access']);
        $this->assertSame('private-refresh', SpotifyConnection::find(1)->refresh_token);
        $this->assertSame('browser-key', SpotifyConnection::find(1)->playback_key);
        Http::assertSentCount(1);
    }

    public function test_revoked_refresh_tokens_remove_playback_access_without_exposing_provider_details(): void
    {
        $this->connection()->update(['expires_at' => now()->subMinute()]);
        Http::fake(['accounts.spotify.com/api/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'private-detail'], 400)]);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback/token')->assertStatus(503)->assertDontSee('private-detail');
        $this->assertNull(SpotifyConnection::find(1)->playback_key);
        $this->postJson('/spotify/playback/token')->assertForbidden();
    }

    public function test_similar_playlist_starts_at_the_clicked_track_and_skips_unavailable_matches(): void
    {
        $this->connection();
        $first = str_repeat('a', 22);
        $second = str_repeat('b', 22);
        Http::fake([
            'labs.api.listenbrainz.org/spotify-id-from-mbid/*' => Http::sequence()
                ->push([['recording_mbid' => self::RECORDING, 'spotify_track_ids' => [$first]]])
                ->push([])
                ->push([['recording_mbid' => '40000000-0000-4000-8000-000000000004', 'spotify_track_ids' => [$second]]]),
            'api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => []]]),
            'api.spotify.com/v1/me/player/play*' => Http::response('', 204),
        ]);

        $response = $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', [
            'recording_mbid' => self::RECORDING,
            'device_id' => 'device',
            'playlist' => [
                ['recording_mbid' => self::RECORDING, 'title' => 'First', 'artist' => 'Artist'],
                ['recording_mbid' => '30000000-0000-4000-8000-000000000003', 'title' => 'Unavailable', 'artist' => 'Artist'],
                ['recording_mbid' => '40000000-0000-4000-8000-000000000004', 'title' => 'Third', 'artist' => 'Artist'],
            ],
        ])->assertOk();

        $response->assertJsonPath('spotify_ids', [$first, $second])->assertJsonPath('unavailable', ['Unavailable']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.spotify.com/v1/me/player/play?device_id=device'
            && $request['uris'] === ['spotify:track:' . $first, 'spotify:track:' . $second]);
    }

    public function test_play_resolves_the_recording_and_targets_only_the_requested_device(): void
    {
        $this->connection();
        $spotifyId = str_repeat('a', 22);
        Http::fake([
            'labs.api.listenbrainz.org/spotify-id-from-mbid/*' => Http::response([['recording_mbid' => self::RECORDING, 'spotify_track_ids' => [$spotifyId]]]),
            'api.spotify.com/v1/me/player/play*' => Http::response('', 204),
        ]);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', ['recording_mbid' => self::RECORDING, 'device_id' => 'my-device'])->assertOk()->assertExactJson(['spotify_id' => $spotifyId]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://api.spotify.com/v1/me/player/play?device_id=my-device'
            && $request->hasHeader('Authorization', 'Bearer private-access')
            && $request['uris'] === ['spotify:track:' . $spotifyId]);
        Http::assertSentCount(2);
    }

    public function test_unmapped_recordings_fall_back_to_spotify_track_search(): void
    {
        $this->connection();
        $spotifyId = str_repeat('b', 22);
        Http::fake([
            'labs.api.listenbrainz.org/spotify-id-from-mbid/*' => Http::response([]),
            'api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => [['id' => $spotifyId, 'name' => 'Example track', 'artists' => [['name' => 'Example artist']]]]]]),
            'api.spotify.com/v1/me/player/play*' => Http::response('', 204),
        ]);

        $this->withSession(['spotify_playback' => 'browser-key'])
            ->postJson('/spotify/playback', [
                'recording_mbid' => self::RECORDING,
                'title' => 'Example track',
                'artist' => 'Example artist',
                'device_id' => 'device',
            ])
            ->assertOk()
            ->assertExactJson(['spotify_id' => $spotifyId]);

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.spotify.com/v1/search?')
            && $request['q'] === 'Example artist Example track'
            && $request['type'] === 'track'
            && $request['limit'] == 5);
        Http::assertSentCount(3);
    }

    public function test_search_skips_covers_and_other_versions_and_caches_a_matching_track(): void
    {
        $wrongId = str_repeat('a', 22);
        $correctId = str_repeat('b', 22);
        Http::fake(['api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => [
            ['id' => $wrongId, 'name' => 'Example track', 'artists' => [['name' => 'Cover artist']]],
            ['id' => $wrongId, 'name' => 'Example track - Live', 'artists' => [['name' => 'Example artist']]],
            ['id' => $wrongId, 'name' => 'Example track - Remix', 'artists' => [['name' => 'Example artist']]],
            ['id' => $wrongId, 'name' => 'Example track', 'artists' => [['name' => 'Example artist']], 'is_playable' => false],
            ['id' => $correctId, 'name' => 'EXAMPLE  TRACK', 'artists' => [['name' => 'Example artist']]],
        ]]])]);
        $this->connection();
        $spotify = app(SpotifyService::class);
        $this->assertSame($correctId, $spotify->findTrackId(' Example track ', 'Example artist'));
        $this->assertSame($correctId, $spotify->findTrackId('example track', 'example artist'));
        Http::assertSentCount(1);
    }

    public function test_search_skips_short_exact_matches(): void
    {
        $shortId = str_repeat('a', 22);
        $correctId = str_repeat('b', 22);
        Http::fake(['api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => [
            ['id' => $shortId, 'name' => 'Example track', 'artists' => [['name' => 'Example artist']], 'is_playable' => true, 'duration_ms' => 20000],
            ['id' => $correctId, 'name' => 'Example track', 'artists' => [['name' => 'Example artist']], 'is_playable' => true, 'duration_ms' => 180000],
        ]]])]);
        $this->connection();

        $this->assertSame($correctId, app(SpotifyService::class)->findTrackId('Example track', 'Example artist'));
        Http::assertSentCount(1);
    }

    public function test_search_does_not_play_an_unmatched_cover(): void
    {
        $this->connection();
        Http::fake([
            'labs.api.listenbrainz.org/spotify-id-from-mbid/*' => Http::response([]),
            'api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => [
                ['id' => str_repeat('a', 22), 'name' => 'Example track', 'artists' => [['name' => 'Cover artist']]],
            ]]]),
        ]);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', [
            'recording_mbid' => self::RECORDING,
            'title' => 'Example track',
            'artist' => 'Example artist',
            'device_id' => 'device',
        ])->assertNotFound();
        Http::assertSentCount(2);
    }

    #[DataProvider('mappingFailures')]
    public function test_mapping_failures_use_spotify_search_when_metadata_is_available(bool $connectionFailure, bool $metadataAvailable): void
    {
        $this->connection();
        $spotifyId = str_repeat('b', 22);
        Http::fake([
            'labs.api.listenbrainz.org/spotify-id-from-mbid/*' => $connectionFailure ? Http::failedConnection() : Http::response([], 503),
            'api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => [
                ['id' => $spotifyId, 'name' => 'Example track', 'artists' => [['name' => 'Example artist']]],
            ]]]),
            'api.spotify.com/v1/me/player/play*' => Http::response('', 204),
        ]);
        $response = $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', [
            'recording_mbid' => self::RECORDING,
            ...($metadataAvailable ? ['title' => 'Example track', 'artist' => 'Example artist'] : []),
            'device_id' => 'device',
        ]);

        if ($metadataAvailable) {
            $response->assertOk()->assertExactJson(['spotify_id' => $spotifyId]);
            Http::assertSentCount(3);
        } else {
            $response->assertStatus(503);
            Http::assertSentCount(1);
        }
    }

    public static function mappingFailures(): array
    {
        return [
            'HTTP error' => [false, true],
            'connection failure' => [true, true],
            'no search metadata' => [false, false],
        ];
    }

    public function test_unmapped_recordings_do_not_start_playback(): void
    {
        $this->connection();
        Http::fake(['labs.api.listenbrainz.org/spotify-id-from-mbid/*' => Http::response([])]);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', ['recording_mbid' => self::RECORDING, 'device_id' => 'device'])->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_invalid_track_ids_are_rejected_and_spotify_errors_are_safe(): void
    {
        $this->connection();
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback', ['spotify_id' => 'https://invalid.example/', 'device_id' => 'device'])->assertUnprocessable();
        Http::assertNothingSent();
        Http::fake(['api.spotify.com/v1/me/player/play*' => Http::response(['error' => 'private-detail'], 403)]);
        $this->postJson('/spotify/playback', ['spotify_id' => str_repeat('a', 22), 'device_id' => 'device'])->assertStatus(503)->assertDontSee('private-detail');
    }

    public function test_disconnect_and_reconnection_revoke_old_browser_access(): void
    {
        $connection = $this->connection();
        $this->withSession(['spotify_playback' => 'browser-key'])->delete('/spotify/disconnect')->assertRedirect('/');
        $this->postJson('/spotify/playback/token')->assertForbidden();
        $connection->update(['access_token' => 'new-access', 'playback_key' => 'new-key']);
        $this->withSession(['spotify_playback' => 'browser-key'])->postJson('/spotify/playback/token')->assertForbidden();
        Http::assertNothingSent();
    }

    private function connection(): SpotifyConnection
    {
        return SpotifyConnection::create([
            'id' => 1,
            'access_token' => 'private-access',
            'refresh_token' => 'private-refresh',
            'expires_at' => now()->addHour(),
            'playback_key' => 'browser-key',
        ]);
    }
}
