@extends('layouts.app')

@section('content')
    @if (! $connected)
        <div class="welcome">
            <section>
                <h1>Your music.<br>A starting point.</h1>
                <p class="intro">Connect Spotify to explore the tracks and artists you keep coming back to.</p>
                <p>This is the first step towards personal music discovery. For now, explore the data Spotify makes available to your account.</p>

                @if ($configured)
                    <a class="button" href="{{ route('spotify.connect') }}">Connect Spotify</a>
                @else
                    <button class="button" disabled>Connect Spotify</button>
                    <p class="hint">Add your Spotify Client ID and encryption key to <code>.env</code> to get started. Setup instructions are in the README.</p>
                @endif
            </section>

            <aside class="connection-info" aria-labelledby="connection-heading">
                <h2 id="connection-heading">A read-only connection</h2>
                <p>Explore your top tracks, top artists, recent listening, saved tracks and playlists.</p>
                <ul>
                    <li>No changes to your Spotify library.</li>
                    <li>No manual history import required.</li>
                    <li>Stay connected until you choose to disconnect.</li>
                </ul>
                <p class="hint">Your connection is encrypted and saved on this installation. You can also import your extended listening history to improve discovery.</p>
            </aside>
        </div>
    @else
        <div class="page-heading">
            <div>
                <h1>Your listening</h1>
                <p>Connected as {{ $profile['display_name'] ?? 'Spotify listener' }}.</p>
            </div>
            <form method="POST" action="{{ route('spotify.disconnect') }}">
                @csrf
                @method('DELETE')
                <button class="button button-secondary" type="submit">Disconnect Spotify</button>
            </form>
        </div>

        <nav class="tabs" aria-label="Listening data">
            @foreach ($sections as $key => $settings)
                <a href="{{ route('dashboard', ['section' => $key, 'range' => $range]) }}" @if ($section === $key) aria-current="page" @endif>{{ $settings['label'] }}</a>
            @endforeach
        </nav>

        <section aria-labelledby="section-heading">
            <div class="section-heading">
                <div>
                    <h2 id="section-heading">{{ $sections[$section]['label'] }}</h2>
                    <p class="hint">{{ $section === 'playlists' ? 'Up to 20 playlists, as returned by Spotify.' : 'Up to 20 results, as returned by Spotify.' }}</p>
                </div>
                @if (str_starts_with($section, 'top-'))
                    <form method="GET" action="{{ route('dashboard') }}" class="range-form">
                        <input type="hidden" name="section" value="{{ $section }}">
                        <label class="visually-hidden" for="range">Listening period</label>
                        <select name="range" id="range">
                            @foreach ($ranges as $value => $label)
                                <option value="{{ $value }}" @selected($range === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <button class="button button-secondary" type="submit">Apply</button>
                    </form>
                @endif
            </div>

            @if ($error)
                <div class="empty-state">
                    <h3>This data is unavailable</h3>
                    <p>Try another section or refresh this page later.</p>
                </div>
            @elseif (empty($items))
                <div class="empty-state">
                    <h3>No results yet</h3>
                    <p>Spotify returned no data for this view. Try another period or section.</p>
                </div>
            @else
                <ol class="results">
                    @foreach ($items as $item)
                        @continue(! $item)
                        @php
                            $record = $item['track'] ?? $item;
                            $image = $record['album']['images'][0]['url'] ?? $record['images'][0]['url'] ?? null;
                            $url = $record['external_urls']['spotify'] ?? null;
                            $description = isset($record['artists'])
                                ? implode(', ', array_column($record['artists'], 'name'))
                                : ($record['owner']['display_name'] ?? 'Artist');
                            $metadata = match ($section) {
                                'recent' => \Illuminate\Support\Carbon::parse($item['played_at'])->format('d M Y · H:i') . ' UTC',
                                'saved' => 'Saved ' . \Illuminate\Support\Carbon::parse($item['added_at'])->format('d M Y'),
                                default => $record['album']['name'] ?? null,
                            };
                        @endphp
                        @if (in_array($section, ['top-tracks', 'recent', 'saved']) && ! empty($record['id']))
                            @include('partials.track', [
                                'track' => [
                                    'spotify_id' => $record['id'],
                                    'title' => $record['name'],
                                    'artist' => $record['artists'][0]['name'] ?? $description,
                                    'cover_url' => $image,
                                ],
                                'number' => $loop->iteration,
                                'metadata' => $metadata,
                                'discover' => false,
                                'similar' => in_array($section, ['top-tracks', 'recent', 'saved']),
                            ])
                        @else
                            <li>
                                <span class="result-number" aria-hidden="true">{{ $loop->iteration }}</span>
                                @if ($image)
                                    <img class="artwork" src="{{ $image }}" alt="" width="48" height="48" loading="lazy">
                                @else
                                    <span class="artwork artwork-empty" aria-hidden="true"></span>
                                @endif
                                <div class="result-title">
                                    @if ($url)
                                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $record['name'] ?? 'Unavailable track' }}</a>
                                    @else
                                        <span>{{ $record['name'] ?? 'Unavailable track' }}</span>
                                    @endif
                                    <span class="hint">{{ $description }}</span>
                                </div>
                            </li>
                        @endif
                    @endforeach
                </ol>

                <details class="response-data">
                    <summary>View response data</summary>
                    <pre>{{ json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                </details>
            @endif

            <p class="source">Data provided by <a href="https://open.spotify.com/" target="_blank" rel="noopener noreferrer">Spotify</a>. Top items reflect Spotify’s calculated affinity, not play counts.</p>
        </section>
    @endif
@endsection
