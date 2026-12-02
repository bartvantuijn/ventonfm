# AGENTS.md

## Project

VentonFM is a self-hosted music discovery application built with Laravel 12. Recommendation quality and privacy are the product priorities. The current iteration connects Spotify and experiments with artist-based discovery, local likes and feedback.

## Reference and conventions

- Noton is the primary reference for project structure, naming, formatting, Docker, documentation and CI/CD. Prefer its existing patterns over introducing a separate approach.
- When aligning project files, copy Noton's relevant files and structure with only necessary product-specific changes. Do not add extra documentation, tooling or cleanup beyond that reference without a concrete need.
- Match the reference where applicable; omit product-specific functionality such as Filament, document management and Ollama unless needed.
- For class style, use Noton's `Pin`, `Category`, `FileImportService` and `PinnedItems` as concrete references: descriptive domain names, explicit view data, readable query chains and short comments explaining intent. Prefer convention over redundant model configuration.
- Match Noton’s model layout: properties first, then `casts()` with its standard PHPDoc, then domain methods. Put attribute keys on separate lines. Use short English comments above meaningful processing steps, without adding docblocks to every method.
- Match Noton’s fluent Eloquent and Collection style. Extract helpers for real reuse or substantial processing steps; do not add helpers solely to give a block a name. Keep the existing Laravel HTTP client and framework features.
- Keep changes small, readable and pragmatic. Read nearby code before editing and use Laravel's built-in functionality.
- Do not add speculative abstractions, dependencies or features. Discuss significant product and architecture decisions with Bart.
- Communicate in concise, informal Dutch.

## Structure

- `app/Http/Controllers`: dashboard and Spotify connection flow.
- `app/Services/SpotifyService.php`: PKCE, encrypted installation-wide connection, refresh tokens and read-only API requests.
- `app/Services/MusicDiscoveryService.php`: MusicBrainz search and ListenBrainz candidates, with shared caching and request pacing.
- `track_feedback`: one permanent library per installation, independent of browser cookies and Spotify sessions. Spotify and MusicBrainz IDs are optional alternatives; liking a track must not require a MusicBrainz lookup.
- `listening_events`: optional extended-history import. Deduplicate listens, retain only music preference fields and never extract or retain the uploaded ZIP. Listening history is an implicit signal, not a like.
- Discovery reuses its candidate pool for up to 30 minutes; feedback filters that pool locally. Import, connection changes and explicit refresh invalidate it.
- `resources/views` and `resources/css`: Blade and styles, built with Vite.
- `docker/`: Noton-style entrypoint, PHP-FPM, Caddy and Supervisor.
- `docker-compose.yaml`: ignored local configuration, matching Noton’s direct port mapping, external development network and shared MySQL server. Do not add virtual-host settings.
- `docker-compose.example.yaml`: self-hosting with the GHCR image, PostgreSQL and persistent storage.
- `docs/setup.md`: installation, Spotify configuration and operational details.

## Checks

```bash
composer cs
composer test
npm run build
```

Rector and Pint follow Noton's configuration. Tests must fake external APIs and use an isolated database. Never clear or reset an existing database for tests.

## Privacy and configuration

- Preserve existing `.env` values, especially `APP_KEY` and Spotify configuration.
- Never expose tokens, keys, session files or private database contents in output, images or logs.
- Keep database files and runtime data out of Docker build contexts and Git.
- Use public npm and Packagist registries for dependency changes. Do not inherit machine-specific mirrors into lockfiles.
- Spotify uses PKCE; no Client Secret is required. Do not add scopes beyond the current feature's needs.
- Future recommendation work must account for Spotify's access and data-use restrictions. Do not invent recommendation accuracy claims.

## Git

- Match recent relevant commits. Default to short imperative English messages without a prefix unless the current task has a required ticket.
- Commit and push only when explicitly requested. Do not amend published commits without permission.
- The copied CI style workflow follows Noton's existing automatic formatting convention.
