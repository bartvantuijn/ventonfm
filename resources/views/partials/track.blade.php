<li>
    @isset($number)
        <span class="result-number" aria-hidden="true">{{ $number }}</span>
    @endisset
    @if ($track['cover_url'] ?? null)
        <img class="artwork" src="{{ $track['cover_url'] }}" alt="" loading="lazy" width="48" height="48">
    @else
        <span class="artwork artwork-empty" aria-hidden="true"></span>
    @endif
    <div class="result-title">
        <button class="track-title track-play" type="button" data-recording="{{ $track['recording_mbid'] ?? '' }}" data-spotify="{{ $track['spotify_id'] ?? '' }}" data-title="{{ $track['title'] }}" data-artist="{{ $track['primary_artist'] ?? $track['artist'] }}" @isset($playlistIndex) data-playlist-index="{{ $playlistIndex }}" @endisset aria-label="Play {{ $track['title'] }}">{{ $track['title'] }}</button>
        <span class="hint">{{ $track['artist'] }}</span>
        @if ($track['seeds'] ?? null)
            <span class="hint">Inspired by {{ $track['inspired_by'] ?? implode(', ', $track['seeds']) }}.</span>
        @endif
    </div>
    @if ($metadata ?? null)
        <span class="result-meta">{{ $metadata }}</span>
    @endif
    <div class="track-actions">
        <button class="button button-secondary track-play" type="button" data-recording="{{ $track['recording_mbid'] ?? '' }}" data-spotify="{{ $track['spotify_id'] ?? '' }}" data-title="{{ $track['title'] }}" data-artist="{{ $track['primary_artist'] ?? $track['artist'] }}" @isset($playlistIndex) data-playlist-index="{{ $playlistIndex }}" @endisset aria-label="Play {{ $track['title'] }}">Play</button>
        @if ($similar ?? false)
            <a class="button button-secondary heart-button" href="{{ route('discovery.similar', ['recording_mbid' => $track['recording_mbid'] ?? null, 'title' => $track['title'], 'artist' => $track['primary_artist'] ?? $track['artist']]) }}" aria-label="Find similar tracks to {{ $track['title'] }}" title="Find similar tracks">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m20 20-4.2-4.2"/><path d="M8.5 11h5M11 8.5v5"/></svg>
            </a>
        @endif
        @include('partials.track-feedback')
    </div>
</li>
