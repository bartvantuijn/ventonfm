@extends('layouts.app')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Liked tracks</h1>
            <p>Your favourites in VentonFM. Independent of your Spotify library.</p>
        </div>
        <a class="button" href="{{ route('discovery') }}">Discover music</a>
    </div>

    <section class="track-search" aria-labelledby="search-heading">
        <h2 id="search-heading">Add a favourite</h2>
        <form class="search-form" method="GET" action="{{ route('likes') }}">
            <div>
                <label class="visually-hidden" for="q">Search by artist or track</label>
                <input type="search" id="q" name="q" value="{{ request('q') }}" placeholder="Artist, track or both" maxlength="150" required>
            </div>
            <button class="button button-secondary" type="submit">Search</button>
        </form>

        @if ($results)
            <ul class="results search-results">
                @foreach ($results as $track)
                    <li>
                        <div class="result-title"><strong>{{ $track['title'] }}</strong><span class="hint">{{ $track['artist'] }}</span></div>
                        @include('partials.track-feedback')
                    </li>
                @endforeach
            </ul>
        @elseif (request()->filled('q') && ! $error)
            <p class="hint search-results">No tracks found. Try another artist or title.</p>
        @endif
    </section>

    <section aria-labelledby="likes-heading">
        <div class="section-heading"><h2 id="likes-heading">Your favourites · {{ $liked->count() }}</h2></div>
        @if ($liked->isEmpty())
            <div class="empty-state"><h3>No liked tracks yet</h3><p>Find a favourite above, or add a heart while discovering music.</p></div>
        @else
            <ul class="results">
                @foreach ($liked as $track)
                    <li>
                        <div class="result-title"><strong>{{ $track->title }}</strong><span class="hint">{{ $track->artist }}</span></div>
                        @include('partials.track-feedback')
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
