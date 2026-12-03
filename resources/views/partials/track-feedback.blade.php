@php($isLiked = in_array(\App\Models\TrackFeedback::getTrackKey($track['title'], $track['artist']), $likedKeys ?? $liked->pluck('track_key')->all(), true))
<form class="feedback-actions" method="POST" action="{{ route('feedback') }}">
    @csrf
    @foreach (['title', 'artist', 'spotify_id', 'recording_mbid', 'artist_mbid', 'cover_url'] as $field)
        <input type="hidden" name="{{ $field }}" value="{{ $track[$field] ?? '' }}">
    @endforeach
    <button class="button button-secondary heart-button" type="submit" name="feedback" value="{{ $isLiked ? 'remove' : 'liked' }}" aria-pressed="{{ $isLiked ? 'true' : 'false' }}" aria-label="{{ $isLiked ? 'Unlike' : 'Like' }} {{ $track['title'] }}" title="{{ $isLiked ? 'Unlike track' : 'Like track' }}">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="{{ $isLiked ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg>
    </button>
    @if ($discover ?? false)
        <button class="button button-secondary" type="submit" name="feedback" value="disliked">Not for me</button>
        <button class="button button-secondary" type="submit" name="feedback" value="skipped">Skip</button>
    @endif
</form>
