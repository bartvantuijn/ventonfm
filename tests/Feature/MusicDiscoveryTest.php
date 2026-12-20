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

    public function test_similar_tracks_use_one_recording_without_the_discovery_pool_or_artist_fallback(): void
    {
        Cache::put('discovery.pool', ['old' => true]);
        $seed = self::RECORDING;
        $match = '40000000-0000-4000-8000-000000000004';
        Http::fake([
            'labs.api.listenbrainz.org/similar-recordings/*' => Http::response([
                ['recording_mbid' => $seed, 'recording_name' => 'Seed', 'artist_credit_name' => 'Artist', 'score' => 100],
                ['recording_mbid' => $match, 'recording_name' => 'Direct match', 'artist_credit_name' => 'Another artist', 'score' => 90],
            ]),
        ]);

        $this->get('/discover/similar?recording_mbid=' . $seed . '&title=Seed&artist=Artist')
            ->assertOk()
            ->assertSee('Similar to Seed')
            ->assertSee('Direct match')
            ->assertDontSee('Seed</button>', false);

        $this->assertTrue(Cache::has('discovery.pool'));
        Http::assertSentCount(1);
    }

    public function test_similar_tracks_show_an_honest_empty_state_when_the_recording_has_no_direct_matches(): void
    {
        Http::fake(['labs.api.listenbrainz.org/similar-recordings/*' => Http::response([])]);

        $this->get('/discover/similar?recording_mbid=' . self::RECORDING . '&title=Seed&artist=Artist')
            ->assertOk()
            ->assertSee('No similar tracks found')
            ->assertDontSee('Inspired by');
    }

    public function test_similar_tracks_distinguish_unmatched_recordings_and_source_errors(): void
    {
        Http::fake(['labs.api.listenbrainz.org/recording-search/*' => Http::response([])]);
        $this->get('/discover/similar?title=Unknown&artist=Artist')
            ->assertOk()
            ->assertSee('This track could not be matched')
            ->assertDontSee('No similar tracks found');

        Http::fake(['labs.api.listenbrainz.org/similar-recordings/*' => Http::response([], 503)]);
        $this->get('/discover/similar?recording_mbid=40000000-0000-4000-8000-000000000004&title=Seed&artist=Artist')
            ->assertOk()
            ->assertSee('Similar tracks are temporarily unavailable')
            ->assertDontSee('No similar tracks found');
    }

    public function test_favourites_and_spotify_track_rows_offer_a_similar_tracks_action(): void
    {
        TrackFeedback::create([...$this->track(), 'track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked', 'cover_url' => 'https://example.test/cover.jpg']);
        Http::fake([
            'api.spotify.com/v1/me' => Http::response(['display_name' => 'Example listener']),
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [['id' => str_repeat('b', 22), 'name' => 'Top track', 'artists' => [['name' => 'Artist']], 'album' => ['images' => []]]]]),
            'api.spotify.com/v1/me/player/recently-played*' => Http::response(['items' => [['played_at' => now()->toIso8601String(), 'track' => ['id' => str_repeat('a', 22), 'name' => 'Recent', 'artists' => [['name' => 'Artist']], 'album' => ['images' => []]]]]]),
        ]);

        $this->get('/likes')->assertOk()->assertSee('Find similar tracks');
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/')->assertOk()->assertSee('Find similar tracks');
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/?section=recent')->assertOk()->assertSee('Find similar tracks');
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
        $music->shouldNotReceive('findRecording');

        $this->get('/discover')->assertOk()->assertSee('Finding music for you')->assertSee('aria-busy="true"', false);
        $this->assertFalse(Cache::has('discovery.pool'));
        Http::assertNothingSent();

        $music->shouldReceive('getRecommendations')->once()->andReturn([[...$this->track(), 'title' => 'New discovery', 'seeds' => ['Example artist']]]);
        $this->get('/discover', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('New discovery')->assertDontSee('<html', false);
        $this->get('/discover')->assertOk()->assertSee('New discovery')->assertDontSee('Finding music for you');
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
        Http::fake(['api.listenbrainz.org/1/metadata/recording/*' => Http::response([])]);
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

    public function test_connected_spotify_without_recording_matches_does_not_prompt_to_connect_again(): void
    {
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findRecording')->with('Unmatched track', 'Unmatched artist')->andReturn(null);
        $music->shouldReceive('getRecommendations')->once()->withArgs(fn (array $seeds): bool => count($seeds) === 1 && $seeds[0]['recording_mbid'] === null)->andReturn([]);
        Cache::put('discovery.spotify', ['tracks' => [['title' => 'Unmatched track', 'artist' => 'Unmatched artist', 'weight' => 1]], 'expires_at' => now()->addHour()->timestamp]);
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk()->assertSee('No matching suggestions yet')->assertDontSee('Connect Spotify');
        Http::assertNothingSent();
    }

    public function test_liked_tracks_become_seeds_and_all_reviewed_recordings_are_excluded(): void
    {
        TrackFeedback::create($this->track() + ['track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked']);
        $next = [...$this->track(), 'recording_mbid' => '50000000-0000-4000-8000-000000000005', 'title' => 'New discovery', 'seeds' => ['Example artist']];
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')
            ->with([['title' => 'Example track', 'artist' => 'Example artist', 'recording_mbid' => self::RECORDING, 'weight' => 2]], [self::RECORDING])->once()->andReturn([$next]);

        $this->get('/discover?load=1')->assertOk()->assertSee('New discovery');
        $this->post('/feedback', [...$next, 'feedback' => 'skipped'])->assertRedirect();
        $this->assertDatabaseCount('track_feedback', 1);
        $this->assertSame([TrackFeedback::getTrackKey($next['title'], $next['artist'])], session('discovery.skipped'));
    }

    public function test_track_signals_combine_and_seed_selection_limits_each_artist(): void
    {
        ListeningEvent::create([
            'event_key' => hash('sha256', 'history'),
            'spotify_id' => str_repeat('a', 22),
            'track_key' => TrackFeedback::getTrackKey('Favourite', 'Example artist'),
            'title' => 'Favourite',
            'artist' => 'Example artist',
            'played_at' => now(),
            'ms_played' => 180000,
            'skipped' => false,
        ]);
        foreach (['Favourite', 'Second', 'Third'] as $title) {
            TrackFeedback::create([...$this->track(), 'title' => $title, 'track_key' => TrackFeedback::getTrackKey($title, 'Example artist'), 'feedback' => 'liked']);
        }
        Cache::put('discovery.spotify', ['tracks' => [['title' => 'Favourite', 'artist' => 'Example artist', 'weight' => 1]], 'expires_at' => now()->addHour()->timestamp]);
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->once()->withArgs(function (array $seeds): bool {
            $this->assertCount(2, $seeds);
            $this->assertSame('Favourite', $seeds[0]['title']);
            $this->assertSame(self::RECORDING, $seeds[0]['recording_mbid']);
            $this->assertEquals(5, $seeds[0]['weight']);
            $this->assertEquals(2, $seeds[1]['weight']);

            return true;
        })->andReturn([]);
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])->get('/discover?load=1')->assertOk();
        Http::assertNothingSent();
    }

    public function test_imported_history_weights_starting_tracks_before_broader_spotify_views(): void
    {
        TrackFeedback::create([...$this->track(), 'title' => 'Explicit favourite', 'artist' => 'Liked artist', 'track_key' => TrackFeedback::getTrackKey('Explicit favourite', 'Liked artist'), 'feedback' => 'liked']);
        foreach (range(1, 8) as $play) {
            ListeningEvent::create([
                'event_key' => hash('sha256', 'history-' . $play),
                'spotify_id' => str_repeat('a', 22),
                'track_key' => TrackFeedback::getTrackKey('Most replayed', 'History artist'),
                'title' => 'Most replayed',
                'artist' => 'History artist',
                'played_at' => now()->subDays($play),
                'ms_played' => 180000,
                'skipped' => false,
            ]);
        }
        Cache::put('discovery.spotify', ['tracks' => [
            ['title' => 'Spotify favourite', 'artist' => 'Spotify artist', 'weight' => 1],
        ], 'expires_at' => now()->addHour()->timestamp]);
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findRecording')->twice()->andReturn(['recording_mbid' => self::RECORDING]);
        $music->shouldReceive('getRecommendations')->once()->withArgs(function (array $seeds): bool {
            $this->assertSame('Most replayed', $seeds[0]['title']);
            $weights = array_column($seeds, 'weight', 'title');
            $this->assertGreaterThan($weights['Spotify favourite'], $weights['Most replayed']);
            $this->assertLessThanOrEqual($weights['Explicit favourite'], $weights['Most replayed']);

            return true;
        })->andReturn([]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')
            ->assertOk();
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
        $music->shouldReceive('findRecording')->with('Example track', 'Example artist')->once()->andReturn(['recording_mbid' => self::RECORDING]);
        $music->shouldReceive('getRecommendations')->with([['title' => 'Example track', 'artist' => 'Example artist', 'recording_mbid' => self::RECORDING, 'weight' => 1]], [])->once()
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
            ->get('/discover?load=1')->assertOk()->assertSee('New discovery')->assertSee('Your likes and imported history can still be used')->assertDontSee('private-detail');
    }

    public function test_recording_matching_rejects_covers_and_different_versions(): void
    {
        Http::fake(['labs.api.listenbrainz.org/recording-search/*' => Http::response([
            ['recording_name' => 'Example track', 'artist_credit_name' => 'Cover artist', 'recording_mbid' => self::ARTIST],
            ['recording_name' => 'Example track (live)', 'artist_credit_name' => 'Example artist', 'recording_mbid' => self::ARTIST],
            ['recording_name' => 'Example track', 'artist_credit_name' => 'Example artist', 'recording_mbid' => self::RECORDING],
        ])]);
        $music = app(MusicDiscoveryService::class);
        $this->assertSame(self::RECORDING, $music->findRecording('Example track', 'Example artist')['recording_mbid']);
        $this->assertNull($music->findRecording('Missing track', 'Example artist'));
    }

    public function test_one_failed_lookup_does_not_discard_other_starting_tracks(): void
    {
        Http::fake(['labs.api.listenbrainz.org/recording-search/*' => Http::sequence()->push([], 503)->push([
            ['recording_mbid' => self::RECORDING, 'recording_name' => 'Available track', 'artist_credit_name' => 'Available artist'],
        ])]);
        $this->partialMock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->once()->withArgs(fn (array $seeds): bool => count($seeds) === 1 && $seeds[0]['recording_mbid'] === self::RECORDING)
            ->andReturn([$this->track() + ['seeds' => ['Available track']]]);
        Cache::put('discovery.spotify', ['tracks' => [
            ['title' => 'Unavailable track', 'artist' => 'Unavailable artist', 'weight' => 1],
            ['title' => 'Available track', 'artist' => 'Available artist', 'weight' => 1],
        ], 'expires_at' => now()->addHour()->timestamp]);
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk()->assertSee('Example track')->assertSee('Some favourite tracks could not be matched');
    }

    public function test_discovery_shows_ten_varied_tracks_and_feedback_does_not_replace_the_player(): void
    {
        $tracks = [];
        for ($i = 1; $i <= 15; $i++) {
            $tracks[] = [...$this->track(), 'recording_mbid' => sprintf('20000000-0000-4000-8000-%012d', $i), 'title' => 'Suggestion ' . $i, 'artist' => 'Artist ' . intdiv($i, 3), 'seeds' => ['Favourite']];
        }
        Cache::put('discovery.pool', ['tracks' => $tracks, 'known' => [], 'has_seeds' => true, 'error' => null]);
        $response = $this->get('/discover');
        $response->assertOk()->assertSee('id="spotify-player"', false);
        $this->assertSame(10, substr_count($response->getContent(), 'class="button button-secondary track-play"'));
        $this->get('/discover', ['X-Requested-With' => 'XMLHttpRequest'])->assertDontSee('id="spotify-player"', false);
        $this->postJson('/feedback', [...$tracks[0], 'feedback' => 'liked'], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJsonStructure(['status']);
        $this->assertDatabaseHas('track_feedback', ['title' => 'Suggestion 1', 'feedback' => 'liked']);
        Http::assertNothingSent();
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

        $this->get('/discover?load=1')->assertOk()->assertSee('No matching suggestions yet');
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

    public function test_recommendations_normalise_similarity_combine_track_weights_and_cache_responses(): void
    {
        $other = '60000000-0000-4000-8000-000000000006';
        $candidate = ['recording_mbid' => self::RECORDING, 'recording_name' => 'Example track', 'artist_credit_name' => 'Example artist', 'caa_release_mbid' => self::ARTIST, 'score' => 100];
        Http::fake(['musicbrainz.org/ws/2/artist/*' => Http::response(['artists' => []]), 'labs.api.listenbrainz.org/similar-recordings/*' => Http::response([
            $candidate, $candidate, [...$candidate, 'recording_mbid' => $other],
        ])]);
        $music = app(MusicDiscoveryService::class);
        $seeds = [
            ['recording_mbid' => self::ARTIST, 'title' => 'First seed', 'artist' => 'First artist', 'weight' => 3],
            ['recording_mbid' => $other, 'title' => 'Second seed', 'artist' => 'Second artist', 'weight' => 1],
        ];
        $tracks = $music->getRecommendations($seeds, [$other]);
        $this->assertCount(1, $tracks);
        $this->assertEquals(4, $tracks[0]['score']);
        $this->assertSame(['First seed — First artist', 'Second seed — Second artist'], $tracks[0]['seeds']);
        $this->assertSame('https://coverartarchive.org/release/' . self::ARTIST . '/front-250', $tracks[0]['cover_url']);
        $this->assertSame($tracks, $music->getRecommendations($seeds, [$other]));
        Http::assertSentCount(4);
    }

    public function test_a_failed_similarity_source_keeps_other_track_results(): void
    {
        Http::fake(['musicbrainz.org/ws/2/artist/*' => Http::response(['artists' => []]), 'labs.api.listenbrainz.org/similar-recordings/*' => Http::sequence()->push([], 503)->push([
            ['recording_mbid' => self::RECORDING, 'recording_name' => 'Example track', 'artist_credit_name' => 'Example artist', 'score' => 5],
        ])]);
        $tracks = app(MusicDiscoveryService::class)->getRecommendations([
            ['recording_mbid' => self::ARTIST, 'title' => 'First', 'artist' => 'Artist', 'weight' => 1],
            ['recording_mbid' => '60000000-0000-4000-8000-000000000006', 'title' => 'Second', 'artist' => 'Artist', 'weight' => 1],
        ], []);
        $this->assertCount(1, $tracks);
        $this->assertSame('Example track', $tracks[0]['title']);
    }

    public function test_results_limit_a_dominant_seed_and_show_fewer_varied_tracks(): void
    {
        $tracks = [];

        for ($i = 0; $i < 64; $i++) {
            $tracks[] = [...$this->track(), 'recording_mbid' => sprintf('20000000-0000-4000-8000-%012d', $i + 1), 'title' => 'Dominant ' . $i, 'artist' => 'Artist ' . $i, 'seeds' => ['Dominant favourite']];
        }

        $tracks[] = [...$this->track(), 'recording_mbid' => '20000000-0000-4000-8000-000000000999', 'title' => 'Alternative', 'artist' => 'Alternative artist', 'seeds' => ['Alternative favourite']];
        Cache::put('discovery.pool', ['tracks' => $tracks, 'known' => [], 'has_seeds' => true, 'error' => null]);

        $this->get('/discover')->assertOk()->assertViewHas('tracks', function ($tracks): bool {
            $this->assertCount(4, $tracks);
            $this->assertSame(3, $tracks->where('inspired_by', 'Dominant favourite')->count());
            $this->assertSame(1, $tracks->where('inspired_by', 'Alternative favourite')->count());

            return true;
        });
    }

    public function test_spotify_can_fill_a_batch_without_likes_or_recording_matches(): void
    {
        $ids = array_map(fn ($i) => sprintf('50000000-0000-4000-8000-%012d', $i), range(1, 20));
        $metadata = [];

        foreach ($ids as $i => $id) {
            $metadata[$id] = ['recording' => ['name' => 'New song ' . $i], 'artist' => ['name' => 'Suggested artist ' . intdiv($i, 2), 'artists' => [['artist_mbid' => self::ARTIST]]]];
        }

        Http::fake([
            'api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => [['name' => 'Favourite', 'artists' => [['name' => 'Taste artist']]]]]),
            'api.spotify.com/v1/me/tracks*' => Http::response(['items' => []]),
            'api.spotify.com/v1/me/player/recently-played*' => Http::response(['items' => []]),
            'labs.api.listenbrainz.org/recording-search/*' => Http::response([]),
            'musicbrainz.org/ws/2/artist/*' => Http::response(['artists' => [['id' => self::ARTIST, 'name' => 'Taste artist']]]),
            'api.listenbrainz.org/1/lb-radio/artist/*' => Http::response([self::ARTIST => array_map(fn ($id) => ['recording_mbid' => $id], $ids)]),
            'api.listenbrainz.org/1/metadata/recording/*' => Http::response($metadata),
        ]);

        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])
            ->get('/discover?load=1')->assertOk()->assertViewHas('tracks', fn ($tracks): bool => $tracks->count() === 10);
        $this->assertDatabaseCount('track_feedback', 0);
    }

    public function test_many_likes_do_not_crowd_out_spotify_and_imported_history(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            TrackFeedback::create([...$this->track(), 'title' => 'Like ' . $i, 'artist' => 'Artist ' . $i, 'track_key' => TrackFeedback::getTrackKey('Like ' . $i, 'Artist ' . $i), 'feedback' => 'liked']);
        }

        ListeningEvent::create(['event_key' => hash('sha256', 'history'), 'spotify_id' => str_repeat('a', 22), 'track_key' => TrackFeedback::getTrackKey('History song', 'History artist'), 'title' => 'History song', 'artist' => 'History artist', 'played_at' => now(), 'ms_played' => 180000, 'skipped' => false]);
        Cache::put('discovery.spotify', ['tracks' => [['title' => 'Spotify song', 'artist' => 'Spotify artist', 'weight' => 1]], 'expires_at' => now()->addHour()->timestamp]);
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findRecording')->andReturn(['recording_mbid' => self::RECORDING]);
        $music->shouldReceive('getRecommendations')->once()->withArgs(function (array $seeds): bool {
            $this->assertCount(12, $seeds);
            $this->assertContains('Spotify song', array_column($seeds, 'title'));
            $this->assertContains('History song', array_column($seeds, 'title'));

            return true;
        })->andReturn([]);
        $this->withSession(['spotify' => ['access_token' => 'private-token', 'expires_at' => now()->addHour()->timestamp]])->get('/discover?load=1')->assertOk();
        Http::assertNothingSent();
    }

    public function test_existing_likes_get_artwork_without_changing_their_preference_or_order(): void
    {
        $updated = now()->subDays(3)->startOfSecond();
        $track = TrackFeedback::create([...$this->track(), 'track_key' => TrackFeedback::getTrackKey('Example track', 'Example artist'), 'feedback' => 'liked', 'updated_at' => $updated]);
        Http::fake(['api.listenbrainz.org/1/metadata/recording/*' => Http::response([
            self::RECORDING => ['recording' => ['name' => 'Example track'], 'artist' => ['name' => 'Example artist'], 'release' => ['caa_release_mbid' => self::ARTIST]],
        ])]);
        $url = 'https://coverartarchive.org/release/' . self::ARTIST . '/front-250';
        $this->get('/likes')->assertOk()->assertSee($url)->assertSee('class="track-title track-play"', false);
        $this->assertSame($url, $track->fresh()->cover_url);
        $this->assertTrue($track->fresh()->updated_at->equalTo($updated));
        $this->assertSame('liked', $track->fresh()->feedback);
        Http::assertSentCount(1);
    }

    public function test_likes_save_artwork_and_reject_non_https_urls(): void
    {
        $url = 'https://coverartarchive.org/release/' . self::ARTIST . '/front-250';
        $this->postJson('/feedback', [...$this->track(), 'cover_url' => $url, 'feedback' => 'liked'])->assertRedirect();
        $this->assertDatabaseHas('track_feedback', ['cover_url' => $url, 'feedback' => 'liked']);
        $this->postJson('/feedback', [...$this->track(), 'cover_url' => 'http://example.org/cover.jpg', 'feedback' => 'liked'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_navigation_returns_a_complete_page_instead_of_a_discovery_fragment(): void
    {
        $this->get('/discover', ['X-Requested-With' => 'XMLHttpRequest', 'X-VentonFM-Navigation' => '1'])
            ->assertOk()->assertSee('<html', false)->assertSee('id="spotify-player"', false)->assertSee('Finding music for you');
        Http::assertNothingSent();
    }

    public function test_artist_radio_fallback_stops_after_three_attempts(): void
    {
        Http::fake(['musicbrainz.org/ws/2/artist/*' => Http::response(['artists' => []])]);
        $seeds = collect(['Unknown one', 'Unknown two', 'Unknown three', 'Unknown four'])->map(fn ($artist): array => ['recording_mbid' => null, 'title' => 'Favourite', 'artist' => $artist, 'weight' => 1])->all();

        $this->assertSame([], app(MusicDiscoveryService::class)->getRecommendations($seeds, []));
        Http::assertSentCount(3);
    }

    private function track(): array
    {
        return ['recording_mbid' => self::RECORDING, 'artist_mbid' => self::ARTIST, 'title' => 'Example track', 'cover_url' => null, 'artist' => 'Example artist'];
    }
}
