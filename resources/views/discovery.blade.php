@extends('layouts.app')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Discover</h1>
            <p>New music, inspired by the tracks you love.</p>
        </div>
        <form method="POST" action="{{ route('discovery.refresh') }}">
            @csrf
            <button class="button button-secondary" type="submit" @disabled($loading ?? false)>Refresh suggestions</button>
        </form>
    </div>

    <p id="discovery-status" class="hint" role="status"></p>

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
            @if ($tracks->isNotEmpty())
                <ul class="results discovery-results" aria-label="Music suggestions">
                    @foreach ($tracks as $track)
                        <li>
                            @if ($track['cover_url'] ?? null)
                                <img class="artwork" src="{{ $track['cover_url'] }}" alt="" loading="lazy" width="48" height="48">
                            @else
                                <span class="artwork artwork-empty" aria-hidden="true"></span>
                            @endif
                            <div class="result-title">
                                <a href="https://open.spotify.com/search/{{ rawurlencode($track['artist'] . ' ' . $track['title']) }}" target="_blank" rel="noopener noreferrer">{{ $track['title'] }}</a>
                                <span>{{ $track['artist'] }}</span>
                                <span class="hint">Inspired by {{ implode(', ', $track['seeds']) }}.</span>
                            </div>
                            <div class="track-actions">
                                <button class="button button-secondary track-play" type="button" data-recording="{{ $track['recording_mbid'] }}" aria-label="Play {{ $track['title'] }}">Play</button>
                                @include('partials.track-feedback', ['discover' => true])
                            </div>
                        </li>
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

    @include('partials.player')

    <p class="source">Suggestions and recording information from <a href="https://listenbrainz.org/" target="_blank" rel="noopener noreferrer">ListenBrainz</a> and <a href="https://musicbrainz.org/" target="_blank" rel="noopener noreferrer">MusicBrainz</a>.</p>
@endsection
