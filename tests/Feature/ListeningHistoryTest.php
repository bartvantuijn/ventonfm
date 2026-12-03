<?php

namespace Tests\Feature;

use App\Models\ListeningEvent;
use App\Models\TrackFeedback;
use App\Services\ListeningHistoryImportService;
use App\Services\MusicDiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class ListeningHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_history_import_is_optional(): void
    {
        $this->get('/history')->assertOk()->assertSee('No history imported yet');
        Http::assertNothingSent();
    }

    public function test_uploads_import_music_once_without_creating_likes_or_retaining_private_fields(): void
    {
        $rows = [$this->listen(), $this->listen(), [...$this->listen(), 'ts' => '2025-01-02T10:00:00Z'], ['spotify_track_uri' => null]];
        Cache::put('discovery.pool', ['old' => true]);

        $this->post('/history', ['history' => $this->archive(['Streaming_History_Audio_2025.json' => json_encode($rows)])])->assertRedirect('/history')->assertSessionHas('status');
        $this->assertDatabaseCount('listening_events', 2);
        $this->assertDatabaseCount('track_feedback', 0);
        $this->assertFalse(Cache::has('discovery.pool'));
        $this->assertArrayNotHasKey('ip_addr', ListeningEvent::first()->getAttributes());

        $this->post('/history', ['history' => $this->archive(['Streaming_History_Audio_2025.json' => json_encode($rows)])])->assertRedirect('/history');
        $this->assertDatabaseCount('listening_events', 2);
        $this->get('/history')->assertSee('2 listens across 1 tracks');
        Http::assertNothingSent();
    }

    public function test_import_counts_remain_correct_across_files_and_batches(): void
    {
        $rows = [];

        for ($index = 0; $index < 501; $index++) {
            $rows[] = [...$this->listen(), 'ts' => gmdate('Y-m-d\TH:i:s\Z', 1735689600 + $index)];
        }

        $upload = $this->archive([
            'Streaming_History_Audio_2024.json' => json_encode($rows),
            'Streaming_History_Audio_2025.json' => json_encode([$rows[0], ['spotify_track_uri' => null]]),
        ]);
        $result = app(ListeningHistoryImportService::class)->fromZip($upload->getRealPath());

        $this->assertSame(['imported' => 501, 'duplicates' => 1], $result);
        $this->assertDatabaseCount('listening_events', 501);
    }

    public function test_an_invalid_file_rolls_back_the_entire_import(): void
    {
        $this->post('/history', ['history' => $this->archive([
            'Streaming_History_Audio_2024.json' => json_encode([$this->listen()]),
            'Streaming_History_Audio_2025.json' => '{broken',
        ])])->assertSessionHasErrors('history');

        $this->assertDatabaseCount('listening_events', 0);
    }

    public function test_other_zip_files_and_invalid_music_records_are_rejected(): void
    {
        $this->post('/history', ['history' => $this->archive(['unrelated.json' => '[]'])])->assertSessionHasErrors('history');
        $this->post('/history', ['history' => $this->archive(['Streaming_History_Audio_2025.json' => json_encode([[...$this->listen(), 'ms_played' => -1]])])])->assertSessionHasErrors('history');
        $this->post('/history', ['history' => $this->archive(['Streaming_History_Audio_2025.json' => json_encode([[...$this->listen(), 'ts' => '2025-02-31T10:00:00Z']])])])->assertSessionHasErrors('history');
        $this->assertDatabaseCount('listening_events', 0);
    }

    public function test_listening_history_supplies_recommendation_seeds_without_spotify_or_likes(): void
    {
        $upload = $this->archive(['Streaming_History_Audio_2025.json' => json_encode([$this->listen()])]);
        app(ListeningHistoryImportService::class)->fromZip($upload->getRealPath());
        $artistId = '30000000-0000-4000-8000-000000000003';
        $music = $this->mock(MusicDiscoveryService::class);
        $music->shouldReceive('findRecording')->with('Known track', 'Example artist')->once()->andReturn(['recording_mbid' => $artistId]);
        $music->shouldReceive('getRecommendations')->with([['title' => 'Known track', 'artist' => 'Example artist', 'recording_mbid' => $artistId, 'weight' => 2]], [])->once()->andReturn([
            ['recording_mbid' => '20000000-0000-4000-8000-000000000002', 'artist_mbid' => $artistId, 'artist' => 'Example artist', 'title' => 'Known track', 'seeds' => ['Example artist']],
            ['recording_mbid' => '40000000-0000-4000-8000-000000000004', 'artist_mbid' => $artistId, 'artist' => 'Example artist', 'title' => 'New discovery', 'seeds' => ['Example artist']],
        ]);

        $this->get('/discover?load=1')->assertOk()->assertSee('New discovery')->assertDontSee('Known track');
        $this->assertDatabaseCount('track_feedback', 0);
    }

    public function test_skips_and_short_plays_do_not_become_positive_history_signals(): void
    {
        $rows = [
            $this->listen(),
            [...$this->listen(), 'master_metadata_album_artist_name' => 'Skipped artist', 'skipped' => true],
            [...$this->listen(), 'master_metadata_album_artist_name' => 'Brief artist', 'ms_played' => 1000],
        ];
        // Distinct tracks make these genuinely distinct listening events.
        $rows[1]['spotify_track_uri'] = 'spotify:track:' . str_repeat('b', 22);
        $rows[2]['spotify_track_uri'] = 'spotify:track:' . str_repeat('c', 22);
        $upload = $this->archive(['Streaming_History_Audio_2025.json' => json_encode($rows)]);
        app(ListeningHistoryImportService::class)->fromZip($upload->getRealPath());

        $this->assertSame(['Example artist'], ListeningEvent::getStartingTracks()->pluck('artist')->all());
    }

    public function test_repeated_discovery_and_feedback_use_the_prepared_pool_without_external_requests(): void
    {
        $artistId = '30000000-0000-4000-8000-000000000003';
        TrackFeedback::create(['track_key' => TrackFeedback::getTrackKey('Favourite', 'Example artist'), 'recording_mbid' => '10000000-0000-4000-8000-000000000001', 'artist_mbid' => $artistId, 'title' => 'Favourite', 'artist' => 'Example artist', 'feedback' => 'liked']);
        $first = ['recording_mbid' => '20000000-0000-4000-8000-000000000002', 'artist_mbid' => $artistId, 'artist' => 'Example artist', 'title' => 'First suggestion', 'seeds' => ['Example artist']];
        $second = [...$first, 'recording_mbid' => '40000000-0000-4000-8000-000000000004', 'title' => 'Second suggestion'];
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->once()->andReturn([$first, $second]);

        $this->get('/discover?load=1')->assertSee('First suggestion');
        $this->post('/feedback', [...$first, 'feedback' => 'liked'])->assertRedirect();
        $this->get('/discover?load=1')->assertSee('Second suggestion')->assertDontSee('First suggestion');
        Http::assertNothingSent();
    }

    public function test_repeated_recent_listening_counts_more_than_one_long_play_or_old_listening(): void
    {
        $rows = [];

        for ($day = 1; $day <= 4; $day++) {
            $rows[] = [...$this->listen(), 'ts' => now()->subDays($day)->format('Y-m-d\TH:i:s\Z')];
            $rows[] = [...$this->listen(), 'spotify_track_uri' => 'spotify:track:' . str_repeat('b', 22), 'master_metadata_album_artist_name' => 'Old favourite', 'ts' => now()->subYears(5)->subDays($day)->format('Y-m-d\TH:i:s\Z')];
        }

        $rows[] = [...$this->listen(), 'spotify_track_uri' => 'spotify:track:' . str_repeat('c', 22), 'master_metadata_album_artist_name' => 'One long play', 'ts' => now()->subDay()->format('Y-m-d\TH:i:s\Z'), 'ms_played' => 10000000];
        $upload = $this->archive(['Streaming_History_Audio_2025.json' => json_encode($rows)]);
        app(ListeningHistoryImportService::class)->fromZip($upload->getRealPath());
        $artists = ListeningEvent::getStartingTracks()->keyBy('artist');

        $this->assertGreaterThan($artists['Old favourite']['weight'], $artists['Example artist']['weight']);
        $this->assertGreaterThan($artists['One long play']['weight'], $artists['Example artist']['weight']);
    }

    public function test_exhausted_candidates_are_refilled_once(): void
    {
        $artistId = '30000000-0000-4000-8000-000000000003';
        TrackFeedback::create(['track_key' => TrackFeedback::getTrackKey('Favourite', 'Example artist'), 'recording_mbid' => '10000000-0000-4000-8000-000000000001', 'artist_mbid' => $artistId, 'title' => 'Favourite', 'artist' => 'Example artist', 'feedback' => 'liked']);
        $first = ['recording_mbid' => '20000000-0000-4000-8000-000000000002', 'artist_mbid' => $artistId, 'artist' => 'Example artist', 'title' => 'First suggestion', 'seeds' => ['Example artist']];
        $second = [...$first, 'recording_mbid' => '40000000-0000-4000-8000-000000000004', 'title' => 'Refilled suggestion'];
        $this->mock(MusicDiscoveryService::class)->shouldReceive('getRecommendations')->twice()->andReturn([$first], [$second]);

        $this->get('/discover?load=1')->assertSee('First suggestion');
        $this->post('/feedback', [...$first, 'feedback' => 'disliked']);
        $this->get('/discover?load=1')->assertSee('Refilled suggestion');
    }

    private function listen(): array
    {
        return ['ts' => '2025-01-01T10:00:00Z', 'ms_played' => 180000, 'spotify_track_uri' => 'spotify:track:' . str_repeat('a', 22), 'master_metadata_track_name' => 'Known track', 'master_metadata_album_artist_name' => 'Example artist', 'skipped' => false, 'ip_addr' => 'private-test-value'];
    }

    private function archive(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ventonfm-history-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString('Spotify Extended Streaming History/' . $name, $contents);
        }

        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        return UploadedFile::fake()->createWithContent('history.zip', $contents);
    }
}
