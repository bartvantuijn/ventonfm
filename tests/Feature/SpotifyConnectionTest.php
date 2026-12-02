<?php

namespace Tests\Feature;

use App\Models\SpotifyConnection;
use App\Services\SpotifyService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SpotifyConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.spotify.client_id' => 'test-client']);
        Http::preventStrayRequests();
    }

    public function test_it_requires_configuration_before_connecting(): void
    {
        config(['services.spotify.client_id' => null]);

        $this->get('/spotify/connect')
            ->assertRedirect('/')
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_it_requires_a_valid_spotify_encryption_key(): void
    {
        foreach (['', 'invalid-key'] as $key) {
            config(['services.spotify.encryption_key' => $key]);

            $this->get('/spotify/connect')
                ->assertRedirect('/')
                ->assertSessionHas('error');

            $this->assertFalse(app(SpotifyService::class)->isConnected());
        }

        Http::assertNothingSent();
    }

    public function test_the_saved_connection_survives_an_application_key_change(): void
    {
        config(['services.spotify.encryption_key' => config('app.key')]);

        DB::table('spotify_connections')->insert([
            'id' => 1,
            'access_token' => Crypt::encryptString('existing-access'),
            'refresh_token' => Crypt::encryptString('existing-refresh'),
        ]);

        $key = Encrypter::generateKey('AES-256-CBC');
        config(['app.key' => 'base64:' . base64_encode($key)]);
        Crypt::swap(new Encrypter($key, 'AES-256-CBC'));

        $this->assertTrue(app(SpotifyService::class)->isConnected());
        $this->assertSame('existing-access', SpotifyConnection::find(1)->access_token);
        $this->assertSame('existing-refresh', SpotifyConnection::find(1)->refresh_token);

        SpotifyConnection::find(1)->update(['access_token' => 'renewed-access']);

        $this->assertSame('renewed-access', SpotifyConnection::find(1)->access_token);
    }

    public function test_it_starts_a_read_only_pkce_flow(): void
    {
        $response = $this->get('/spotify/connect');
        $response->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $oauth = session('spotify_oauth');

        $this->assertSame('https://accounts.spotify.com/authorize', strtok($response->headers->get('Location'), '?'));
        $this->assertSame($oauth['state'], $query['state']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $oauth['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->assertStringNotContainsString('modify', $query['scope']);
        $this->assertStringNotContainsString('playback', $query['scope']);
        $this->assertArrayNotHasKey('client_secret', $query);
        Http::assertNothingSent();
    }

    public function test_it_exchanges_a_valid_code_and_consumes_the_oauth_state(): void
    {
        Http::fake(['accounts.spotify.com/api/token' => Http::response([
            'access_token' => 'private-access',
            'refresh_token' => 'private-refresh',
            'expires_in' => 3600,
        ])]);

        $this->withSession(['spotify_oauth' => $this->oauth()])
            ->get('/spotify/callback?state=test-state&code=test-code')
            ->assertRedirect('/')
            ->assertSessionMissing('spotify_oauth');

        $this->assertSame('private-access', SpotifyConnection::find(1)->access_token);
        $this->assertSame('private-refresh', SpotifyConnection::find(1)->refresh_token);

        Http::assertSent(fn (Request $request) => $request['code'] === 'test-code'
            && $request['code_verifier'] === 'test-verifier'
            && $request['client_id'] === 'test-client'
            && ! isset($request['client_secret']));

        $this->get('/spotify/callback?state=test-state&code=test-code')->assertSessionHas('error');
        Http::assertSentCount(1);
    }

    public function test_it_rejects_mismatched_missing_and_expired_states(): void
    {
        foreach (['wrong', '', 'test-state'] as $state) {
            $oauth = $this->oauth();
            $oauth['expires_at'] = $state === 'test-state' ? now()->subMinute()->timestamp : $oauth['expires_at'];

            $this->withSession(['spotify_oauth' => $oauth])
                ->get('/spotify/callback?state=' . $state . '&code=test-code')
                ->assertRedirect('/')
                ->assertSessionHas('error')
                ->assertSessionMissing('spotify');
        }

        Http::assertNothingSent();
    }

    public function test_denied_consent_does_not_exchange_a_token(): void
    {
        $this->withSession(['spotify_oauth' => $this->oauth()])
            ->get('/spotify/callback?state=test-state&error=access_denied')
            ->assertRedirect('/')
            ->assertSessionHas('error')
            ->assertSessionMissing('spotify_oauth')
            ->assertSessionMissing('spotify');

        Http::assertNothingSent();
    }

    public function test_token_exchange_errors_are_not_exposed_to_the_browser(): void
    {
        Http::fake(['accounts.spotify.com/api/token' => Http::response([
            'error' => 'invalid_grant',
            'error_description' => 'sensitive-upstream-detail',
        ], 400)]);

        $this->withSession(['spotify_oauth' => $this->oauth()])
            ->get('/spotify/callback?state=test-state&code=test-code')
            ->assertRedirect('/')
            ->assertSessionMissing('spotify');

        $this->assertStringNotContainsString('sensitive-upstream-detail', session('error'));
    }

    public function test_disconnect_removes_the_saved_connection_without_an_api_request(): void
    {
        SpotifyConnection::create(['id' => 1, 'access_token' => 'private-access', 'refresh_token' => 'private-refresh', 'expires_at' => now()->addHour()]);

        $this->withSession(['spotify' => ['access_token' => 'private-access']])
            ->delete('/spotify/disconnect')
            ->assertRedirect('/')
            ->assertSessionMissing('spotify');

        $this->assertNull(SpotifyConnection::find(1)->access_token);
        Http::assertNothingSent();
    }

    public function test_connection_tokens_are_encrypted_and_hidden_and_survive_session_expiry(): void
    {
        $this->withSession(['spotify' => ['access_token' => 'private-access', 'refresh_token' => 'private-refresh', 'expires_at' => now()->addHour()->timestamp]]);
        $spotify = app(SpotifyService::class);
        $this->assertTrue($spotify->isConnected());
        $connection = SpotifyConnection::find(1);
        $this->assertStringNotContainsString('private-access', $connection->getRawOriginal('access_token'));
        $this->assertStringNotContainsString('private-refresh', $connection->getRawOriginal('refresh_token'));
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());

        $this->flushSession();
        $this->assertTrue($spotify->isConnected());
        Http::assertNothingSent();
    }

    public function test_an_old_browser_session_cannot_restore_an_explicitly_disconnected_connection(): void
    {
        $spotify = app(SpotifyService::class);
        $spotify->disconnect();
        $this->withSession(['spotify' => ['access_token' => 'old-access', 'expires_at' => now()->addHour()->timestamp]]);

        $this->assertFalse($spotify->isConnected());
        $this->assertNull(SpotifyConnection::find(1)->access_token);
    }

    private function oauth(): array
    {
        return [
            'state' => 'test-state',
            'verifier' => 'test-verifier',
            'expires_at' => now()->addMinutes(10)->timestamp,
        ];
    }
}
