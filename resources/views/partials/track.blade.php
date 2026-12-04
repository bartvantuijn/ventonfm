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
        <button class="track-title track-play" type="button" data-recording="{{ $track['recording_mbid'] ?? '' }}" data-spotify="{{ $track['spotify_id'] ?? '' }}" data-title="{{ $track['title'] }}" data-artist="{{ $track['primary_artist'] ?? $track['artist'] }}" aria-label="Play {{ $track['title'] }}">{{ $track['title'] }}</button>
        <span class="hint">{{ $track['artist'] }}</span>
        @if ($track['seeds'] ?? null)
            <span class="hint">Inspired by {{ $track['inspired_by'] ?? implode(', ', $track['seeds']) }}.</span>
        @endif
    </div>
    @if ($metadata ?? null)
        <span class="result-meta">{{ $metadata }}</span>
    @endif
    <div class="track-actions">
        <button class="button button-secondary track-play" type="button" data-recording="{{ $track['recording_mbid'] ?? '' }}" data-spotify="{{ $track['spotify_id'] ?? '' }}" data-title="{{ $track['title'] }}" data-artist="{{ $track['primary_artist'] ?? $track['artist'] }}" aria-label="Play {{ $track['title'] }}">Play</button>
        @include('partials.track-feedback')
    </div>
</li>
