@extends('layouts.app')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Listening history</h1>
            <p>Your long-time favourites can help shape your next discovery.</p>
        </div>
        <a class="button button-secondary" href="{{ route('discovery') }}">Discover music</a>
    </div>

    <section class="track-search" aria-labelledby="import-heading">
        <h2 id="import-heading">Import your Spotify history</h2>
        <p class="hint">Choose your Extended Streaming History ZIP, up to 25 MB. You can upload it again later; existing listens are skipped.</p>
        <form class="search-form" method="POST" action="{{ route('history.store') }}" enctype="multipart/form-data" data-navigation-url="{{ route('history') }}">
            @csrf
            <div>
                <label for="history">Spotify ZIP export</label>
                <input type="file" id="history" name="history" accept=".zip,application/zip" required>
            </div>
            <button class="button" type="submit">Import history</button>
        </form>
        <p class="source">Only music, timestamps, listening duration and skip status are saved locally. IP addresses and device details are not imported. The ZIP is not kept.</p>
    </section>

    <section aria-labelledby="history-heading">
        <h2 id="history-heading">Your imported listening</h2>
        @if ($listens)
            <p>{{ number_format($listens) }} listens across {{ number_format($tracks) }} tracks, from {{ \Carbon\Carbon::parse($firstPlayed)->format('d M Y') }} to {{ \Carbon\Carbon::parse($lastPlayed)->format('d M Y') }}.</p>
            <p class="hint">Repeated listening across days and recent favourites help choose starting tracks. A listen does not automatically become a like.</p>
        @else
            <p class="hint">No history imported yet. You can already discover music using Spotify or your liked tracks.</p>
        @endif
    </section>
@endsection
