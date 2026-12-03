<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="referrer" content="no-referrer">
        <title>VentonFM</title>
        @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/jquery.js', 'resources/js/main.js'])
    </head>
    <body class="with-player">
        <header class="header">
            <a class="brand" href="{{ route('dashboard') }}"><img src="{{ asset('images/logo.svg') }}" alt="VentonFM" width="110" height="21"></a>
            <nav class="main-nav" aria-label="Main navigation">
                <a href="{{ route('discovery') }}" @if (request()->routeIs('discovery')) aria-current="page" @endif>Discover</a>
                <a href="{{ route('likes') }}" @if (request()->routeIs('likes')) aria-current="page" @endif>Liked tracks</a>
                <a href="{{ route('history') }}" @if (request()->routeIs('history')) aria-current="page" @endif>History</a>
                <a href="{{ route('dashboard') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif>Spotify</a>
            </nav>
        </header>

        <main>
            @if (session('status'))
                <p class="notice" role="status">{{ session('status') }}</p>
            @endif

            @if ($errors->any())
                <p class="notice notice-error" role="alert">{{ $errors->first() }}</p>
            @endif

            @if ($message = session('error') ?? $error)
                <p class="notice notice-error" role="alert">{{ $message }}</p>
            @endif

            <p id="page-status" class="hint" role="status"></p>
            @yield('content')
        </main>

        @include('partials.player')

        <footer>
            <span>VentonFM · Music discovery, on your terms.</span>
            <a href="https://www.spotify.com/account/apps/" target="_blank" rel="noopener noreferrer">Manage Spotify access</a>
        </footer>
    </body>
</html>
