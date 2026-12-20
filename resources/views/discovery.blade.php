@extends('layouts.app')

@section('content')
    @if (isset($similarTrack))
        <div class="page-heading">
            <div>
                <h1>Similar to {{ $similarTrack['title'] ?? 'this track' }}</h1>
                <p>{{ $similarTrack['artist'] ?? '' }}</p>
            </div>
            <a class="button button-secondary" href="{{ route('discovery') }}">Discover music</a>
        </div>

        @if ($tracks->isNotEmpty())
            <ul class="results discovery-results" aria-label="Similar tracks" data-similar-playlist='@json($tracks->values())'>
                @foreach ($tracks as $track)
                    @include('partials.track', ['discover' => true, 'playlistIndex' => $loop->index])
                @endforeach
            </ul>
            <p class="hint source">Play a track to continue through the available matches below it.</p>
        @elseif ($similarError)
            <section class="empty-state discovery-empty">
                <h2>Similar tracks are temporarily unavailable</h2>
                <p>Try again later. No other recommendation source was used.</p>
            </section>
        @elseif ($unmatched)
            <section class="empty-state discovery-empty">
                <h2>This track could not be matched</h2>
                <p>We could not match this recording for direct similar tracks.</p>
            </section>
        @else
            <section class="empty-state discovery-empty">
                <h2>No similar tracks found</h2>
                <p>We could not find direct recording matches for this track.</p>
            </section>
        @endif
    @else
        <div class="page-heading">
            <div>
                <h1>Discover</h1>
                <p>New music, inspired by the tracks you love.</p>
            </div>
            <form method="POST" action="{{ route('discovery.refresh') }}" data-navigation-url="{{ route('discovery') }}">
                @csrf
                <button class="button button-secondary" type="submit" @disabled($loading ?? false)>Refresh suggestions</button>
            </form>
        </div>

        <div id="discovery-results" aria-live="polite" @if ($loading ?? false) data-url="{{ route('discovery') }}" aria-busy="true" @endif>
            @fragment('suggestions')
            @if ($loading ?? false)
                <section class="empty-state discovery-empty">
                    <p role="status" data-loading>Finding music for you<span class="loading-dots" aria-hidden="true"><i></i><i></i><i></i></span></p>
                    <p role="alert" data-error hidden>Suggestions could not be loaded. <a href="{{ route('discovery') }}">Try again</a>.</p>
                    <noscript><p><a href="{{ route('discovery', ['load' => 1]) }}">Load suggestions</a>.</p></noscript>
                </section>
            @else
                @if ($error && request()->ajax() && ! request()->header('X-VentonFM-Navigation'))
                    <p class="notice notice-error" role="alert">{{ $error }}</p>
                @endif
                @if ($tracks->isNotEmpty())
                    <ul class="results discovery-results" aria-label="Music suggestions">
                        @foreach ($tracks as $track)
                            @include('partials.track', ['discover' => true])
                        @endforeach
                    </ul>
                    <p class="hint source">Like the tracks you enjoy to shape your next suggestions. Refresh to apply new preferences.</p>
                @else
                    <section class="empty-state discovery-empty">
                        <h2>{{ $error ? 'Suggestions are temporarily unavailable' : ($hasSeeds ? 'No matching suggestions yet' : 'Start with something you love') }}</h2>
                        <p>{{ $error ? 'Try again later. Your likes and history are still saved.' : ($hasSeeds ? 'We could not find new matches for your favourite tracks. Try adding another favourite.' : 'Connect Spotify, import your history, or find and like a track yourself.') }}</p>
                        <a class="button" href="{{ route('likes') }}">Find a track</a>
                        @if (! $connected)
                            <a class="button button-secondary" href="{{ route('dashboard') }}">Connect Spotify</a>
                        @endif
                    </section>
                @endif
            @endif
            @endfragment
        </div>
    @endif

    <p class="source">Suggestions and recording information from <a href="https://listenbrainz.org/" target="_blank" rel="noopener noreferrer">ListenBrainz</a> and <a href="https://musicbrainz.org/" target="_blank" rel="noopener noreferrer">MusicBrainz</a>.</p>
@endsection
