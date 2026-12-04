@extends('layouts.app')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Discover</h1>
            <p>A new track. A chance to find your next favourite.</p>
        </div>
        <form method="POST" action="{{ route('discovery.refresh') }}">
            @csrf
            <button class="button button-secondary" type="submit" @disabled($loading ?? false)>Refresh suggestions</button>
        </form>
    </div>

    <div id="discovery-results" aria-live="polite" @if ($loading ?? false) data-url="{{ route('discovery') }}" aria-busy="true" @endif>
        @fragment('suggestions')
        @if ($loading ?? false)
            <section class="empty-state discovery-empty">
                <p role="status" data-loading>Finding music for you…</p>
                <p role="alert" data-error hidden>Suggestions could not be loaded. <a href="{{ route('discovery') }}">Try again</a>.</p>
                <noscript><p><a href="{{ route('discovery', ['load' => 1]) }}">Load suggestions</a>.</p></noscript>
            </section>
        @else
            @if ($error && request()->ajax())
                <p class="notice notice-error" role="alert">{{ $error }}</p>
            @endif
            @if ($track)
                <section class="discovery-track" aria-labelledby="track-heading">
                    <h2 id="track-heading">{{ $track['title'] }}</h2>
                    <p class="track-artist">{{ $track['artist'] }}</p>
                    <p class="hint">Inspired by {{ implode(', ', $track['seeds']) }}.</p>
                    <a class="button" href="{{ route('discovery.play', ['title' => $track['title'], 'artist' => $track['primary_artist'] ?? $track['artist']]) }}" target="_blank" rel="noopener noreferrer">Play on Spotify</a>
                    @include('partials.track-feedback', ['discover' => true])
                </section>
                <p class="hint">Listen first, then choose. New likes shape your next batch of suggestions. Refresh to use them straight away.</p>
            @else
                <section class="empty-state discovery-empty">
                    <h2>{{ $error ? 'Suggestions are temporarily unavailable' : ($hasSeeds ? 'No more suggestions right now' : ($connected ? 'No matching starting points yet' : 'Start with something you love')) }}</h2>
                    <p>{{ $hasSeeds || $error ? 'Try again later or add another favourite to explore a different direction.' : ($connected ? 'Spotify is connected, but we could not match your artists yet. Try adding a favourite.' : 'Connect Spotify for automatic starting points, or find and like a track yourself.') }}</p>
                    <a class="button" href="{{ route('likes') }}">Find a track</a>
                    @if (! $connected)
                        <a class="button button-secondary" href="{{ route('dashboard') }}">Connect Spotify</a>
                    @endif
                </section>
            @endif
        @endif
        @endfragment
    </div>

    <p class="source">Suggestions and recording information from <a href="https://listenbrainz.org/" target="_blank" rel="noopener noreferrer">ListenBrainz</a> and <a href="https://musicbrainz.org/" target="_blank" rel="noopener noreferrer">MusicBrainz</a>.</p>
@endsection
