# Setup

You can self-host VentonFM using [Docker][docker] and Docker Compose or run it locally. This guide explains how to set up the application with a PostgreSQL or MySQL database.

## Requirements

- Docker
- Docker Compose

## Quick Start

1. Create a `docker-compose.yaml` file based on the provided `docker-compose.example.yaml` file in this repository. You can download it or copy its contents manually.

```yaml
services:
  ventonfm:
    container_name: ventonfm
    image: ghcr.io/bartvantuijn/ventonfm:latest
    restart: unless-stopped
    ports:
      - "6687:6687"
    networks:
      - ventonfm
    environment:
      APP_NAME: VentonFM
      APP_ENV: local
      APP_DEBUG: false
      APP_URL: http://127.0.0.1:6687
      APP_LOCALE: en
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: ventonfm_database
      DB_USERNAME: ventonfm_user
      DB_PASSWORD: ventonfm_password
      SESSION_ENCRYPT: true
      SPOTIFY_CLIENT_ID: ${SPOTIFY_CLIENT_ID:-}
      SPOTIFY_ENCRYPTION_KEY: ${SPOTIFY_ENCRYPTION_KEY:-}
      SPOTIFY_REDIRECT_URI: http://127.0.0.1:6687/spotify/callback
    volumes:
      - ./ventonfm-data/uploads:/srv/www/storage/app/public

  postgres:
    container_name: postgres
    image: postgres:16
    restart: unless-stopped
    networks:
      - ventonfm
    environment:
      POSTGRES_DB: ventonfm_database
      POSTGRES_USER: ventonfm_user
      POSTGRES_PASSWORD: ventonfm_password
    volumes:
      - ./postgres-data:/var/lib/postgresql/data

networks:
  ventonfm:
    driver: bridge
```

2. Start VentonFM using Docker Compose:

```bash
docker compose up -d
```

3. Access the application:

```
http://127.0.0.1:6687
```

4. Connect your Spotify account (see [Spotify](#spotify)).

### Local development

You can start VentonFM for local development with or without Docker.

#### Requirements

- PHP 8.2+
- Composer 2.x
- Node.js 20+ and npm

#### Optional

- Docker
- Docker Compose

First, clone the repository and install dependencies:

```bash
git clone https://github.com/bartvantuijn/ventonfm.git
cd ventonfm
composer install --no-scripts
npm install && npm run build
```

#### A) With Docker (recommended)

Copy the example compose file and update values to match your setup:

```bash
cp docker-compose.example.yaml docker-compose.yaml
docker build -t ghcr.io/bartvantuijn/ventonfm:latest .
```

To develop with the source code mounted inside the container, add a bind-mount to your `docker-compose.yaml`:

```yaml
# inside the ventonfm service
volumes:
    - ./:/srv/www
```

This mounts the full project root into the container at `/srv/www`.

Start the containers:

```bash
docker compose up -d
```

Access the application:

```
http://127.0.0.1:6687
```

#### B) Without Docker

Copy the example environment file and update values to match your setup:

```bash
cp .env.example .env
php artisan key:generate
```

Run migrations:

```bash
php artisan migrate
```

Start the app:

```bash
php artisan serve --port=6687
```

Access the application:

```
http://127.0.0.1:6687
```

## Configuration

The default `docker-compose.yaml` uses:

- `ventonfm` (Application container)
- `postgres` (PostgreSQL database)

You can customize the database credentials or switch to MySQL by editing the `docker-compose.yaml`.

## Spotify

Create a Web API app in the [Spotify Developer Dashboard][spotify]. Register this redirect URI for local development:

```text
http://127.0.0.1:6687/spotify/callback
```

Set `SPOTIFY_CLIENT_ID` in `.env` or Compose. The app uses PKCE; a Client Secret is not needed.

If you connect another Spotify account, add it under **Users and Access** in the [Spotify Developer Dashboard][spotify] first. See [Spotify's development mode requirements][spotify-quota].

Generate `SPOTIFY_ENCRYPTION_KEY` once to encrypt the saved Spotify connection. This command only prints a new key; it does not change `APP_KEY`, which the Docker entrypoint generates automatically:

```bash
docker exec ventonfm php artisan key:generate --show
```

Set the printed value as `SPOTIFY_ENCRYPTION_KEY` in `.env` or Compose, keep it unchanged across updates and recreate the container:

```bash
docker compose up -d --force-recreate ventonfm
```

Use the same address when opening VentonFM. Spotify does not accept `localhost` as a callback host. For a public HTTPS domain, update `APP_URL` and `SPOTIFY_REDIRECT_URI` and register that exact callback in Spotify.

The connection reads your top items, recent listening, library and playlists. Playback is enabled separately; connecting for listening data does not control playback. Tokens are encrypted in the database and refreshed automatically, independently of browser sessions.

## Music discovery

Discover uses your Spotify listening, imported history and liked tracks to select favourite recordings and fetch similar-track suggestions from ListenBrainz and MusicBrainz. Feedback is stored locally. Recommendations are experimental; Spotify data-use compliance remains under review.

Suggestions are kept for up to 30 minutes. Use **Refresh suggestions** to apply new preferences immediately. Discover opens immediately and loads a new batch separately; fetching suggestions still depends on external services.

### Playback

For full playback, enable **Web Playback SDK** alongside **Web API** in your Spotify app settings. You need Spotify Premium and a browser that supports encrypted media. Use HTTPS on your server; loopback addresses such as `http://127.0.0.1:6687` work locally.

Click **Enable playback** in the player and approve Spotify's additional permissions. Playback access belongs to that browser session; the installation-wide connection for listening data remains available independently. If your browser blocks autoplay, press **Play** again. Playback uses Spotify's official Web Playback SDK; VentonFM does not download or analyse Spotify audio.

The same player is available on every page. Click a track title or **Play** to listen; navigation, search and feedback keep playback running. Liked tracks, search results and Spotify tracks share the same layout, and artwork is saved with your likes.

Discover alternates between starting tracks and shows up to ten suggestions, with at most two per artist. Spotify listening, imported history and local likes each have room in the starting selection. Sparse recording matches are supplemented with related artists; coverage still depends on the external sources. ListenBrainz's experimental recording similarity uses shared listening patterns, rather than audio features such as tempo or instrumentation. Likes and repeated, recent listens influence the starting tracks; suggestions supported by several favourites rank higher. Mapping to Spotify depends on available recording identifiers, so some suggestions may only be available through their Spotify search link.

### Listening history

You can optionally upload an Extended Streaming History ZIP under **History**. The Docker image accepts ZIP uploads up to 25 MB and allows 256 MB of PHP memory. When running PHP directly, configure `upload_max_filesize=25M`, `post_max_size=26M` and `memory_limit=256M` in your PHP configuration.

## Environment Variables

Key settings such as the application environment, URL, and database credentials can be customized via environment variables in your `docker-compose.yaml` file. Below are some commonly used variables:

- `APP_NAME`: The name of the application (displayed in the UI).
- `APP_ENV`: `local` or `production`, determines how the application behaves.
- `APP_DEBUG`: `true` to enable debug mode.
- `APP_URL`: The base URL where your app will be hosted (e.g. `https://ventonfm.example.com`).
- `APP_LOCALE`: The default locale (e.g. `nl`, `en`).
- `DB_*`: Database connection settings (host, port, user, password, etc.).
- `SPOTIFY_CLIENT_ID`: Client ID of your Spotify app.
- `SPOTIFY_ENCRYPTION_KEY`: Stable encryption key for the saved Spotify connection.
- `SPOTIFY_REDIRECT_URI`: Registered Spotify callback URL.
- `SESSION_ENCRYPT`: Keep `true` to encrypt server-side session data.

> Please note that when `APP_ENV` is **not** set to `local`, VentonFM automatically treats all incoming requests as HTTPS

## Custom Domains and SSL

If you're deploying behind a reverse proxy like Traefik or Nginx, make sure:

- The container exposes port `6687`
- You provide the correct labels for routing (see Traefik documentation)
- Your external Docker network is referenced correctly in `docker-compose.yaml`
- The `APP_URL` environment variable matches the public domain, for example: `APP_URL=https://ventonfm.example.com`
- The `APP_ENV` environment variable is **not** set to `local` so that HTTPS behavior is enforced by the application
- The Spotify redirect URI uses the same public HTTPS domain

Additionally, make sure:

- Port `6687` is open on your host machine and not blocked by firewalls
- You can inspect logs if needed:

```bash
docker compose logs -f ventonfm
```

## Volumes

To ensure persistent storage, the following host directories should be mounted:

```yaml
volumes:
  - ./ventonfm-data/uploads:/srv/www/storage/app/public
```

Additionally, make sure to use `./postgres-data` or `./mysql-data` for database data.

## Updating

When a new version is released:

```bash
docker compose pull
docker compose up --no-deps -d
```

---

[docker]: https://www.docker.com/
[spotify]: https://developer.spotify.com/dashboard
[spotify-quota]: https://developer.spotify.com/documentation/web-api/concepts/quota-modes
