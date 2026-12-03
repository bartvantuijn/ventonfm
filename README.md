<p align="center">
    <img src="public/images/logo.svg" width="250" alt="VentonFM Logo">
</p>

A self-hosted music discovery platform built with [Laravel][laravel], focused on personal recommendations, privacy and self-hosted simplicity.

---

> Please note that **VentonFM** is still under active development

## Installation

See [setup instructions][setup] for how to self-host VentonFM with [Docker][docker] or run it locally.

## Music discovery

VentonFM combines your [Spotify][spotify] listening, imported history and liked tracks to discover music through [ListenBrainz][listenbrainz] and [MusicBrainz][musicbrainz].
Discover shows similar tracks in batches, with optional full playback through Spotify Premium.
Your library and encrypted Spotify connection stay on your own installation. Music metadata is requested from these external services.

> Please note that recommendations are still experimental

---

### License

VentonFM is licensed under the _Functional Source License, Version 1.1_. It's free to use for
internal and non-commercial purposes, but it's not allowed to use a release for commercial purposes (competing use). See our [full license][license] for more details.

### Contributing

This project is under active development. Contributions are welcome.

---

## Screenshots

Screenshots use example data.

![Discover](screenshots/screenshot.jpg)
![Liked tracks](screenshots/screenshot(1).jpg)
![Listening history](screenshots/screenshot(2).jpg)
![Spotify listening](screenshots/screenshot(3).jpg)

[laravel]: https://laravel.com
[setup]: docs/setup.md
[docker]: https://www.docker.com/
[license]: LICENSE.md
[spotify]: https://developer.spotify.com/
[listenbrainz]: https://listenbrainz.org/
[musicbrainz]: https://musicbrainz.org/
