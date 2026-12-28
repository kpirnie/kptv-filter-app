# KPTV Filter App (KPTV Stream Manager)

[![GitHub Issues](https://img.shields.io/github/issues/kpirnie/kptv-filter-app?style=for-the-badge&logo=github&color=006400&logoColor=white&labelColor=000)](https://github.com/kpirnie/kptv-filter-app/issues)
[![Last Commit](https://img.shields.io/github/last-commit/kpirnie/kptv-filter-app?style=for-the-badge&labelColor=000)](https://github.com/kpirnie/kptv-filter-app/commits/main)
[![License: MIT](https://img.shields.io/badge/License-MIT-orange.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=000)](LICENSE)

[![PHP](https://img.shields.io/badge/Up%20To-php8.5-777BB4?logo=php&logoColor=white&style=for-the-badge&labelColor=000)](https://php.net)
[![Discord](https://img.shields.io/badge/Discord-Join-blue?logo=discord&logoColor=white&style=for-the-badge&labelColor=000)](https://discord.gg/bd4Qan3PaN)
[![Kevin Pirnie](https://img.shields.io/badge/www-KevinPirnie.com-000d2d?style=for-the-badge&labelColor=000&logoColor=white&logo=data:image/svg%2Bxml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0ibm9uZSIgc3Ryb2tlPSJ3aGl0ZSIgc3Ryb2tlLXdpZHRoPSIxLjgiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCI+CiAgPGNpcmNsZSBjeD0iMTIiIGN5PSIxMiIgcj0iMTAiLz4KICA8ZWxsaXBzZSBjeD0iMTIiIGN5PSIxMiIgcng9IjQuNSIgcnk9IjEwIi8+CiAgPGxpbmUgeDE9IjIiIHkxPSIxMiIgeDI9IjIyIiB5Mj0iMTIiLz4KICA8bGluZSB4MT0iNC41IiB5MT0iNi41IiB4Mj0iMTkuNSIgeTI9IjYuNSIvPgogIDxsaW5lIHgxPSI0LjUiIHkxPSIxNy41IiB4Mj0iMTkuNSIgeTI9IjE3LjUiLz4KPC9zdmc+Cg==)](https://kevinpirnie.com/)

A self-hosted PHP app for managing IPTV providers, filtering streams, and exporting playlists—either as M3U **or** via an **Xtream Codes–compatible API** endpoint for popular IPTV clients.

> **Disclaimer / Intent**
>
> This project is a stream *manager* and playlist/API *exporter*. It does **not** host content. Use it for legitimate IPTV purposes only.

---

## Features

- **Multi-provider support**
  - Xtream Codes API providers (XC)
  - Direct M3U playlist URL providers
- **Stream library management**
  - Organize streams into types (Live / Series / VOD / Other)
  - Toggle streams active/inactive
  - Browser-based playback testing (HLS `.m3u8` / MPEG-TS `.ts`)
- **Filtering engine (sync-time)**
  - Include name (regex)
  - Exclude name (simple substring)
  - Exclude name (regex)
  - Exclude stream URL (regex)
  - Exclude group/category (regex)
- **Export**
  - **M3U playlist export** (per-user / per-provider)
  - **Xtream Codes API emulation** (`/player_api.php` + stream redirect endpoints)
- **CLI sync toolkit**
  - Pull streams from providers → store in DB
  - Missing stream checks, metadata fixups, cleanup helpers

---

## Requirements

- **PHP 8.4+** (required by `composer.json`)
- PHP extensions typically needed:
  - `openssl`, `curl`, `json`, `mbstring`, `pdo`, `pdo_mysql`
- **Composer** (recommended even if `vendor/` exists)
- Web server:
  - Nginx or Apache (HTTPS strongly recommended)
- Database:
  - **MariaDB** with JSON_TABLE and the utf8mb4_uca1400_ai_ci collation. The UCA 14.0 collations were introduced in MariaDB 10.10. [JSON_TABLE documentation](https://mariadb.com/docs/server/reference/sql-functions/special-functions/json-functions/json_table) [MariaDB Unicode documentation](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/unicode)
  - Existing v2 installations can import [assets/migration.sql](assets/migration.sql) to convert provider costs to exact cents, update dashboard counts, and install the filter deletion routine. Use an account with permission to alter the provider table and manage routines. Make sure the application account can execute the new routine. Import the schema file only for a fresh installation because it drops tables.

---

## Quick start

### 1) Clone the repo

```bash
git clone https://github.com/kpirnie/kptv-filter-app.git
cd kptv-filter-app
```

### 2) Install PHP dependencies

```bash
composer install --no-dev --optimize-autoloader
```

> `vendor/` may already be present, but running Composer ensures dependencies match your environment.

### 3) Create `config.json`

This app expects a `config.json` in the project root (same directory as `index.php`).

Create `config.json` with values appropriate for your deployment. Example:

```json
{
  "appname": "KPTV Stream Manager",
  "debug_app": false,

  "mainuri": "https://your-domain.example/",
  "xcuri": "https://your-domain.example/xc",

  "mainkey": "CHANGE_ME_TO_A_LONG_RANDOM_STRING",
  "mainsecret": "CHANGE_ME_TO_ANOTHER_LONG_RANDOM_STRING",

  "database": {
    "driver": "mysql",
    "server": "localhost",
    "port": 3306,
    "schema": "kptv",
    "username": "kptv",
    "password": "CHANGE_ME",
    "charset": "utf8mb4",
    "collation": "utf8mb4_unicode_ci",
    "tbl_prefix": "kptv_"
  },

  "smtp": {
    "debug": false,
    "server": "smtp.your-domain.example",
    "security": "tls",
    "port": 587,
    "username": "smtp-user",
    "password": "smtp-pass",
    "fromemail": "no-reply@your-domain.example",
    "fromname": "KPTV Stream Manager",
    "forcehtml": true
  }
}
```

**Notes**

- `mainkey` and `mainsecret` are used by the app’s encryption helpers. Use strong random values.
- The login cookie is set with `secure: true`, so **HTTPS is expected**.

### 4) Initialize the database

1. Create an empty database and the application database account.
2. Import [schema.sql](assets/schema.sql), then [routine.sql](assets/routine.sql).

```bash
mariadb --user=admin --password kptv < assets/schema.sql
mariadb --user=admin --password kptv < assets/routine.sql
```

Use the database name configured in `config.json`. Import with an account that can create routines and triggers. The application account needs the table privileges used by the app and `EXECUTE` on the routines, which run with invoker privileges. The shared DataTables library still performs dynamic filtering, sorting, and CRUD under those table privileges.

`schema.sql` drops and recreates the tables. Use it only for a fresh installation. For an existing installation, back up the database, apply any required table changes separately, then install the updated routines and verify the application account’s grants.

### 5) Point your web server at the project root

Your **document root** should be the repo root (the folder containing `index.php`).

---

## Web server setup

### Nginx

A sample include file is provided: [`.nginx.conf`](https://github.com/kpirnie/kptv-filter-app/blob/main/.nginx.conf)

Typical pattern (high level):

- `try_files $uri $uri/ /index.php?$query_string;`
- Block sensitive paths (like `config.json`, `.cache/`, etc.)

> Use the repo’s `.nginx.conf` as your starting point and merge it into your site/server block as appropriate.

### Apache

You’ll need rewrite rules to route requests to `index.php` for “pretty” URLs. A minimal example:

```apacheconf
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

---

## Using the app

### 1) Create an account and log in

- Register at `/users/register`
- Activate via email (SMTP settings required)
- Log in at `/users/login`

On a fresh database, new accounts start as regular users. After activating the first administrator's account, use your database administrator account to grant that specific user the admin role.

```sql
UPDATE kptv_users
SET u_role = 99
WHERE u_name = 'your-admin-username' AND u_active = 1;
```

### 2) Add providers

Go to: **Your Streams → Your Providers**

Supported provider types:

- Xtream Codes API (XC)
- M3U URL

### 3) Add filters (optional)

Go to: **Your Streams → Your Filters**

Filters apply to incoming catalog entries during sync. Existing streams keep their active state when a later filter excludes them. The missing-stream check uses the provider catalog before filters are applied. If a provider has filtering disabled, sync processes all of its incoming streams.

### 4) Sync streams from your providers (CLI)

The sync tool is: [`sync/kptv-sync.php`](https://github.com/kpirnie/kptv-filter-app/blob/main/sync/kptv-sync.php)

```bash
php sync/kptv-sync.php sync
```

Helpful actions:

```bash
php sync/kptv-sync.php testmissing
php sync/kptv-sync.php fixup
php sync/kptv-sync.php cleanup
```

Common options:

```bash
php sync/kptv-sync.php sync --user-id 1
php sync/kptv-sync.php sync --provider-id 32
php sync/kptv-sync.php testmissing --check-all
php sync/kptv-sync.php fixup --ignore logo,channel
```

The CLI requires MariaDB with the `mysql` driver, the `kptv_` table prefix, and the procedures in [assets/routine.sql](assets/routine.sql).

The CLI accepts up to 1 GiB per decoded provider catalog response. Individual episode responses retain a 16 MiB limit.

The CLI returns a nonzero exit code when an action or any selected provider fails. Episode sync reuses a successful refresh for 24 hours when the provider omits the series modification timestamp. Use `episodes --force` to refresh anyway.

### 5) Automate sync with cron (example)

Run every 6 hours:

```cron
0 */6 * * * /usr/bin/php /var/www/kptv-filter-app/sync/kptv-sync.php sync >/dev/null 2>&1
```

---

## Exporting to IPTV apps

KPTV exposes an Xtream Codes–compatible API and stream redirect endpoints.

### Xtream Codes API endpoints

You can use any of these:

- `/player_api.php` (common XC endpoint)
- `/xc` (short endpoint)
- `/api/xtream` (legacy endpoint)

Examples:

- `https://your-domain.example/player_api.php`
- `https://your-domain.example/xc`

### IPTV app login mapping (IMPORTANT)

KPTV authenticates like this:

- **Username** = **Provider ID** (numeric), or `0` for all of your providers
- **Password** = **Export token** from the app

In most IPTV apps that support Xtream Codes:

- **Server/Host/URL**: `https://your-domain.example`  
  (apps that auto-append `/player_api.php` will work against KPTV’s `/player_api.php`)
- **Username**: provider ID (from the Providers page)
- **Password**: your export token from the app

> If your IPTV app allows specifying the full API path, you can set the server URL to `https://your-domain.example/xc` instead.

### Stream redirect endpoints

These are used by IPTV clients automatically:

- `/live/{username}/{password}/{streamId}`
- `/movie/{username}/{password}/{streamId}`
- `/series/{username}/{password}/{streamId}`

KPTV redirects (302) to the actual provider stream URL stored in your database.

---

## M3U playlist export

The app also supports direct M3U exports via routes under:

- `/playlist/{user}/{which}`
- `/playlist/{user}/{provider}/{which}`

Where:

- `{user}` is your export token
- `{provider}` is a provider ID (numeric)
- `{which}` is `live` (live and 24/7), `series` (24/7), `vod`, `episodes` (series episodes), or `all` (live, 24/7, VOD, and episodes).

---

## XMLTV guide

Run the EPG merger with a local output file readable by PHP. By default, the web app looks for `epg.xml` beside the app document root. To use an existing output location, set `epg_path` in `config.json` to its absolute path. Keep the file outside the document root so the web server does not serve the full guide directly.

```bash
epg-sync --input /path/to/xmltv --output /path/to/merged/epg.xml
```

With PHP’s XMLReader extension enabled, `/xmltv.php` and the Xtream EPG actions include programmes for active channels in the authenticated scope. The source guide’s channel IDs must match your stream TVG IDs. Without a readable guide or XMLReader, XMLTV still lists channels and the Xtream EPG actions return empty listings.

---

## Built-in stream proxy (for browser playback / CORS)

The app includes a lightweight proxy endpoint:

- `/proxy/stream?url=<encoded-stream-url>`

It can rewrite HLS playlists (`.m3u8`) to proxy segment URLs, helping browser playback where CORS would otherwise block requests.

The proxy requires a signed-in account and checks each destination against that account's provider origins and any origins configured in `proxy.allowed_domains`. It also validates resolved addresses and redirect destinations.

---

## Front-end assets

Debug mode loads the JavaScript and CSS sources. When debug mode is off, the app uses the bundled assets. Rebuild the bundles after changing their sources before deploying with debug mode off. The build uses Clean-CSS and Terser.

```bash
npm install
npm run build
```

See [package.json](package.json) for the build and watch commands. Use `npm run build` after a change to `assets/js/video.js` or `assets/css/datatables.css`, which the current watch commands do not monitor.

---

## Troubleshooting

- **Blank pages / 500 errors**
  - Ensure `config.json` exists and is readable by PHP.
  - Verify PHP version is 8.4+ and required extensions are installed.
- **Can’t log in / cookies not sticking**
  - The auth cookie is marked `secure`, so you must serve over **HTTPS**.
- **No streams appear after adding providers**
  - Add providers in the UI, then run the CLI sync: `php sync/kptv-sync.php sync`
- **SMTP/activation emails fail**
  - Double-check the `smtp` object in `config.json` and firewall access to your SMTP host.

---

## Contributing

PRs/issues are welcome:

- Issues: <https://github.com/kpirnie/kptv-filter-app/issues>

---

## License

This project is licensed under the **MIT License** — see the [LICENSE](LICENSE) file for details.  
GitHub: <https://github.com/kpirnie/kptv-filter-app/blob/main/LICENSE>
