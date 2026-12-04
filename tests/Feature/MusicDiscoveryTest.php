<?php

namespace Tests\Feature;

use App\Models\ListeningEvent;
use App\Models\TrackFeedback;
use App\Services\MusicDiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MusicDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const RECORDING = '20000000-0000-4000-8000-000000000002';

    private const ARTIST = '30000000-0000-4000-8000-000000000003';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.spotify.client_id' => 'test-client']);
    }

    public function test_discovery_works_without_spotify_or_a_listener_cookie(): void
    {
        $this->get('/discover?load=1')->assertOk()->assertSee('Start with something you love')->assertCookieMissing('ventonfm_listener');
        Http::assertNothingSent();
    }

    public function test_discovery_opens_before_fetching_a_new_batch(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldNotReceive('findArtist');

        $this->get('/discover')->assertOk()->assertSee('Finding music for you')->assertSee('aria-busy="true"', false);
        $this->assertFalse(Cache::has('discovery.pool'));
        Http::assertNothingSent();

        $music->shouldReceive('getRecommendations')->once()->andReturn([[...$this->track(), 'title' => 'New discovery', 'seeds' => ['Example artist']]]);
        $this->get('/discover', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('New discovery')->assertDontSee('<html', false);
        $this->get('/discover')->assertOk()->assertSee('New discovery')->assertDontSee('Finding music for you');
    }

    public function test_discovery_plays_the_exact_spotify_track_when_available(): void
    {
        $spotifyId = str_repeat('a', 22);
        Http::fake(['api.spotify.com/v1/search*' => Http::response([
            'tracks' => ['items' => [['id' => $spotifyId]]],
        ])]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover/play?title=Example%20track&artist=Example%20artist')
            ->assertRedirect('https://open.spotify.com/track/' . $spotifyId);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.spotify.com/v1/search'
            && $request['q'] === 'track:"Example track" artist:"Example artist"'
            && $request['type'] === 'track'
            && $request['limit'] == 1);
    }

    public function test_discovery_falls_back_to_spotify_search_when_no_exact_track_is_available(): void
    {
        Http::fake(['api.spotify.com/v1/search*' => Http::response(['tracks' => ['items' => []]])]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover/play?title=Unknown%20track&artist=Example%20artist')
            ->assertRedirect('https://open.spotify.com/search/Example%20artist%20Unknown%20track');
    }

    public function test_search_results_can_be_liked_and_duplicates_update_the_same_record(): void
    {
        $this->mock(MusicDiscoveryService::class)->shouldReceive('searchTracks')->with('Example artist Example track')->andReturn([$this->track()]);

        $this->get('/likes?q=Example%20artist%20Example%20track')
            ->assertOk()->assertSee('Example track');
        $this->post('/feedback', [...$this->track(), 'feedback' => 'liked'])->assertRedirect();
        $this->post('/feedback', [...$this->track(), 'feedback' => 'disliked'])->assertRedirect();

        $this->assertDatabaseCount('track_feedback', 1);
        $this->assertDatabaseHas('track_feedback', ['feedback' => 'disliked']);
    }

    public function test_an_invalid_music_response_shows_an_error_and_is_not_cached(): void
    {
        Http::fake(['musicbrainz.org/ws/2/recording/*' => Http::sequence()
            ->push('', 200)
            ->push(['recordings' => []])]);

        $this->get('/likes?q=Example')->assertOk()->assertSee('Track search could not be loaded');
        $this->get('/likes?q=Example')->assertOk()->assertDontSee('Track search could not be loaded');
        Http::assertSentCount(2);
    }

    public function test_likes_survive_session_and_cookie_removal(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $this->get('/likes')->assertSee('Example track');
        $this->flushSession();
        $this->get('/likes')->assertSee('Example track')->assertDontSee('Clearing this browser');
        $this->post('/feedback', [...$this->track(), 'feedback' => 'remove'])->assertRedirect();
        $this->assertDatabaseCount('track_feedback', 0);
    }

    public function test_feedback_requires_valid_track_metadata(): void
    {
        $this->post('/feedback', ['feedback' => 'liked'])->assertSessionHasErrors(['title', 'artist', 'spotify_id', 'recording_mbid']);
        $this->post('/feedback', [...$this->track(), 'feedback' => 'unknown'])->assertSessionHasErrors('feedback');
        $this->assertDatabaseCount('track_feedback', 0);
    }

    public function test_a_spotify_track_can_be_liked_and_unliked_without_musicbrainz(): void
    {
        $track = ['spotify_id' => str_repeat('a', 22), 'title' => 'Spotify favourite', 'artist' => 'Example artist'];
        $this->post('/feedback', [...$track, 'feedback' => 'liked'])->assertRedirect();
        $this->assertDatabaseHas('track_feedback', $track + ['feedback' => 'liked', 'recording_mbid' => null]);
        $this->flushSession();
        $this->get('/likes')->assertSee('Spotify favourite')->assertSee('aria-pressed="true"', false);
        $this->post('/feedback', [...$track, 'feedback' => 'remove'])->assertRedirect();
        $this->assertDatabaseCount('track_feedback', 0);
        Http::assertNothingSent();
    }

    public function test_connected_spotify_without_artist_matches_does_not_prompt_to_connect_again(): void
    {
        $this->mock(MusicDiscoveryService::class)->shouldReceive('findArtist')->with('Unmatched artist', null)->andReturn(null);
        Cache::put('discovery.spotify', ['artists' => [['name' => 'Unmatched artist']], 'known' => [], 'expires_at' => now()->addHour()->timestamp]);
        $this->withSession([
            'spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp],
        ])->get('/discover?load=1')->assertOk()->assertSee('Spotify is connected')->assertDontSee('Connect Spotify');
        Http::assertNothingSent();
    }

    public function test_liked_artists_become_seeds_and_all_reviewed_recordings_are_excluded(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $next = [...$this->track(), 'recording_mbid' => '50000000-0000-4000-8000-000000000005', 'title' => 'New discovery', 'seeds' => ['Example artist']];
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')
            ->with([self::ARTIST => ['id' => self::ARTIST, 'name' => 'Example artist', 'weight' => 1]], [self::RECORDING])->once()->andReturn([$next]);

        $this->get('/discover?load=1')->assertOk()->assertSee('New discovery');
        $this->post('/feedback', [...$next, 'feedback' => 'skipped'])->assertRedirect();
        $this->assertDatabaseCount('track_feedback', 1);
        $this->assertSame([TrackFeedback::getTrackKey($next['title'], $next['artist'])], session('discovery.skipped'));
    }

    public function test_repeated_likes_leave_room_for_listening_history_and_sources_combine(): void
    {
        $historyArtist = '40000000-0000-4000-8000-000000000004';
        ListeningEvent::create([
            'event_key' => hash('sha256', 'history'),
            'spotify_id' => str_repeat('a', 22),
            'track_key' => TrackFeedback::getTrackKey('Known track', 'History artist'),
            'title' => 'Known track',
            'artist' => 'History artist',
            'played_at' => now(),
            'ms_played' => 180000,
            'skipped' => false,
        ]);

        for ($artist = 1; $artist <= 3; $artist++) {
            for ($track = 1; $track <= 4; $track++) {
                TrackFeedback::create([
                    'track_key' => TrackFeedback::getTrackKey('Liked track ' . $track, 'Liked artist ' . $artist),
                    'artist_mbid' => '50000000-0000-4000-8000-' . str_pad($artist, 12, '0', STR_PAD_LEFT),
                    'title' => 'Liked track ' . $track,
                    'artist' => 'Liked artist ' . $artist,
                    'feedback' => 'liked',
                ]);
            }
        }

        Cache::put('discovery.spotify', ['artists' => [['name' => 'History artist']], 'known' => [], 'expires_at' => now()->addHour()->timestamp]);
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findArtist')->with('History artist', null)->once()->andReturn(['id' => $historyArtist, 'name' => 'History artist']);
        $music->shouldReceive('findArtist')->with('History artist')->once()->andReturn(['id' => $historyArtist, 'name' => 'History artist']);
        $music->shouldReceive('getRecommendations')->once()->withArgs(function (array $seeds, array $excluded) use ($historyArtist): bool {
            $this->assertCount(3, $seeds);
            $this->assertSame($historyArtist, array_key_first($seeds));
            $this->assertEquals(3, $seeds[$historyArtist]['weight']);

            foreach ($seeds as $artistId => $seed) {
                if ($artistId !== $historyArtist) {
                    $this->assertSame(1.5, $seed['weight']);
                }
            }

            $this->assertSame([], $excluded);

            return true;
        })->andReturn([]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk();
        Http::assertNothingSent();
    }

    public function test_spotify_can_supply_seeds_without_local_likes_and_known_tracks_are_filtered(): void
    {
        $spotifyTrack = ['name' => 'Example track', 'artists' => [['name' => 'Example artist']]];
        Http::fake([
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [$spotifyTrack]]),
            'api.spotify.com/v1/me/tracks*' => Http::response(['items' => [['track' => $spotifyTrack]]]),
            'api.spotify.com/v1/me/player/recently-played*' => Http::response(['items' => [['track' => $spotifyTrack]]]),
        ]);
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findArtist')->with('Example artist', null)->once()->andReturn(['id' => self::ARTIST, 'name' => 'Example artist']);
        $music->shouldReceive('getRecommendations')->with([self::ARTIST => ['id' => self::ARTIST, 'name' => 'Example artist', 'weight' => 1]], [])->once()
            ->andReturn([$this->track() + ['seeds' => ['Example artist']], [...$this->track(), 'title' => 'Unknown track', 'seeds' => ['Example artist']]]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk()->assertSee('Unknown track')->assertDontSee('private-token');
        $this->assertDatabaseCount('track_feedback', 0);
        Http::assertSentCount(3);
    }

    public function test_spotify_failure_does_not_prevent_local_likes_from_working(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        Http::fake(['api.spotify.com/*' => Http::response(['secret' => 'private-detail'], 429)]);
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->once()->andReturn([[...$this->track(), 'title' => 'New discovery', 'seeds' => ['Example artist']]]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk()->assertSee('New discovery')->assertSee('Your available favourites can still be used')->assertDontSee('private-detail');
    }

    public function test_spotify_ids_supply_recommendations_without_likes_even_when_artist_names_differ(): void
    {
        $spotifyId = str_repeat('a', 22);
        $spotifyTrack = ['name' => 'Known track', 'artists' => [['name' => 'Different Spotify name', 'id' => $spotifyId]]];
        Http::fake([
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [$spotifyTrack]]),
            'api.spotify.com/v1/me/tracks*' => Http::response(['items' => [['track' => $spotifyTrack]]]),
            'api.spotify.com/v1/me/player/recently-played*' => Http::response(['items' => [['track' => $spotifyTrack]]]),
            'musicbrainz.org/ws/2/url/*' => Http::response(['relations' => [['artist' => ['id' => self::ARTIST, 'name' => 'Canonical artist']]]]),
        ]);
        $this->partialMock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')
            ->with([self::ARTIST => ['id' => self::ARTIST, 'name' => 'Canonical artist', 'weight' => 1]], [])->once()
            ->andReturn([$this->track() + ['seeds' => ['Canonical artist']]]);

        $this->withSession([
            'spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp],
        ])->get('/discover?load=1')->assertOk()->assertSee('Example track')->assertDontSee('Some starting points could not be loaded');
        $this->assertDatabaseCount('track_feedback', 0);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/ws/2/url/') && $request['resource'] === 'https://open.spotify.com/artist/' . $spotifyId);
        Http::assertSentCount(4);
    }

    public function test_one_failed_artist_lookup_does_not_discard_other_spotify_starting_points(): void
    {
        $firstId = str_repeat('a', 22);
        $secondId = str_repeat('b', 22);
        Http::fake(['musicbrainz.org/ws/2/url/*' => Http::sequence()->push([], 503)->push(['relations' => [['artist' => ['id' => self::ARTIST, 'name' => 'Canonical artist']]]])]);
        $this->partialMock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')
            ->with([self::ARTIST => ['id' => self::ARTIST, 'name' => 'Canonical artist', 'weight' => 1]], [])->once()
            ->andReturn([$this->track() + ['seeds' => ['Canonical artist']]]);

        Cache::put('discovery.spotify', ['artists' => [['name' => 'Unavailable artist', 'id' => $firstId], ['name' => 'Available artist', 'id' => $secondId]], 'known' => [], 'expires_at' => now()->addHour()->timestamp]);
        $this->withSession([
            'spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp],
        ])->get('/discover?load=1')->assertOk()->assertSee('Example track')->assertSee('Some starting points could not be loaded');
    }

    public function test_an_unknown_spotify_url_falls_back_to_artist_name_search(): void
    {
        Http::fake([
            'musicbrainz.org/ws/2/url/*' => Http::response([], 404),
            'musicbrainz.org/ws/2/artist/*' => Http::response(['artists' => [['id' => self::ARTIST, 'name' => 'Example artist']]]),
        ]);

        $artist = app(MusicDiscoveryService::class)->findArtist('Example artist', str_repeat('a', 22));
        $this->assertSame(self::ARTIST, $artist['id']);
        Http::assertSentCount(2);
    }

    public function test_likes_can_be_removed_without_touching_other_feedback(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $this->post('/feedback', [...$this->track(), 'feedback' => 'remove'])->assertRedirect();
        $this->assertDatabaseCount('track_feedback', 0);
    }

    public function test_another_recording_of_an_already_reviewed_track_is_not_suggested(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->once()->andReturn([
            [...$this->track(), 'recording_mbid' => '50000000-0000-4000-8000-000000000005', 'seeds' => ['Example artist']],
        ]);

        $this->get('/discover?load=1')->assertOk()->assertSee('No more suggestions right now');
    }

    public function test_provider_failures_show_a_useful_error_without_upstream_details(): void
    {
        Http::fake(['musicbrainz.org/*' => Http::response(['error' => 'private-detail'], 503)]);
        $this->get('/likes?q=Example')->assertOk()->assertSee('Track search could not be loaded')->assertDontSee('private-detail');
    }

    public function test_musicbrainz_search_resolves_recordings_and_removes_duplicate_results(): void
    {
        $recording = ['id' => self::RECORDING, 'title' => 'Example track', 'artist-credit' => [['name' => 'Example artist', 'artist' => ['id' => self::ARTIST]]]];
        Http::fake(['musicbrainz.org/*' => Http::response(['recordings' => [$recording, [...$recording, 'id' => '50000000-0000-4000-8000-000000000005']]])]);

        $this->assertSame([$this->track()], app(MusicDiscoveryService::class)->searchTracks('Example artist Example track'));
        Http::assertSent(fn (Request $request): bool => $request['query'] === '(recording:"Example" OR artist:"Example") AND (recording:"artist" OR artist:"artist") AND (recording:"Example" OR artist:"Example") AND (recording:"track" OR artist:"track")');
    }

    public function test_recommendations_combine_seed_support_resolve_metadata_and_cache_public_responses(): void
    {
        $other = '60000000-0000-4000-8000-000000000006';
        Http::fake([
            'api.listenbrainz.org/1/lb-radio/artist/*' => Http::response([
                self::ARTIST => [['recording_mbid' => self::RECORDING], ['recording_mbid' => $other]],
            ]),
            'api.listenbrainz.org/1/metadata/recording/*' => Http::response([
                self::RECORDING => ['recording' => ['name' => 'Example track'], 'artist' => ['name' => 'Example artist', 'artists' => [['artist_mbid' => self::ARTIST]]]],
            ]),
        ]);
        $music = app(MusicDiscoveryService::class);
        $seeds = [['id' => self::ARTIST, 'name' => 'First seed', 'weight' => 3], ['id' => $other, 'name' => 'Second seed', 'weight' => 1]];
        $tracks = $music->getRecommendations($seeds, [$other]);

        $this->assertCount(1, $tracks);
        $this->assertSame(['First seed', 'Second seed'], $tracks[0]['seeds']);
        $this->assertSame('Example track', $tracks[0]['title']);
        $this->assertSame($tracks, $music->getRecommendations($seeds, [$other]));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/metadata/recording/') && $request['recording_mbids'] === self::RECORDING);
    }

    private function track(): array
    {
        return ['recording_mbid' => self::RECORDING, 'artist_mbid' => self::ARTIST, 'title' => 'Example track', 'artist' => 'Example artist'];
    }
}
