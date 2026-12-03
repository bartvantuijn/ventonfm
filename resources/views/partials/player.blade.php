<section id="spotify-player" class="music-player" aria-label="Spotify player" data-enabled="{{ $playbackEnabled ? '1' : '0' }}" data-token-url="{{ route('spotify.playback.token') }}" data-play-url="{{ route('spotify.playback') }}">
    <div class="player-content">
        <div class="player-track" aria-live="polite">
            <a id="player-link" href="https://open.spotify.com/" target="_blank" rel="noopener noreferrer"><strong id="player-title">Choose a track to listen</strong></a>
            <span id="player-artist" class="hint">Full playback with Spotify Premium.</span>
        </div>
        <button id="player-toggle" class="button button-secondary" type="button" disabled>Play</button>
        <div class="player-progress">
            <span id="player-position" class="hint">0:00</span>
            <input id="player-seek" type="range" step="1000" min="0" max="0" value="0" aria-label="Playback position" disabled>
        </div>
        <a href="https://open.spotify.com/" target="_blank" rel="noopener noreferrer" aria-label="Open Spotify"><img src="{{ asset('images/spotify.svg') }}" alt="Spotify" width="70" height="21"></a>
        <a id="playback-connect" class="button button-secondary" href="{{ route('spotify.connect', ['playback' => 1]) }}" @if ($playbackEnabled) hidden @endif>Enable playback</a>
    </div>
    <p id="player-message" class="hint player-message" role="status"></p>
</section>
