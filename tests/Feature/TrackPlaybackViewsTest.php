<?php

namespace Tests\Feature;

use App\Models\SpotifyConnection;
use App\Models\TrackFeedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrackPlaybackViewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_player_and_track_controls_are_available_across_pages(): void
    {
        config(['services.spotify.client_id' => 'test-client']);
        Http::preventStrayRequests();
        SpotifyConnection::create(['id' => 1, 'access_token' => 'private-token', 'expires_at' => now()->addHour(), 'playback_key' => 'browser-key']);
        $cover = 'https://i.scdn.co/image/example';
        $spotifyId = str_repeat('a', 22);
        TrackFeedback::create(['track_key' => TrackFeedback::getTrackKey('Favourite', 'Artist'), 'spotify_id' => $spotifyId, 'title' => 'Favourite', 'artist' => 'Artist', 'cover_url' => $cover, 'feedback' => 'liked']);
        Http::fake([
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Example listener']),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [['id' => $spotifyId, 'name' => 'Favourite', 'artists' => [['name' => 'Artist']], 'album' => ['images' => [['url' => $cover]]]]]]),
        ]);
        $this->withSession(['spotify_playback' => 'browser-key']);

        foreach (['/likes', '/history', '/discover', '/'] as $path) {
            $response = $this->get($path)->assertOk()->assertSee('id="spotify-player"', false)->assertSee('data-enabled="1"', false);
            $this->assertSame(1, substr_count($response->getContent(), 'id="spotify-player"'));

            if (in_array($path, ['/likes', '/'])) {
                $response->assertSee($cover)->assertSee('class="track-title track-play"', false)->assertSee('data-spotify="' . $spotifyId . '"', false);
            }
        }
    }
}
