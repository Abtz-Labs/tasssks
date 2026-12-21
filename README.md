# Tasssks

A single-file, self-hosted kanban board built with PHP and SQLite.

No frameworks. No Composer. No build tools. One file, one database, done.

## Concept

Tasssks was born from a desire for simplicity. Most project management tools are bloated, require complex infrastructure, or lock your data behind a subscription. Tasssks takes the opposite approach: drop one PHP file on any server with PHP 8.1+ and you have a fully functional kanban board with multi-user support, guest access, and notifications.

The entire application (backend logic, frontend markup, CSS, and JavaScript) lives in a single `index.php` file. The database is a SQLite file created automatically on first run. Uploads go into a single directory. That's the whole stack.

## Features

- Drag-and-drop cards and columns
- Multiple projects with customizable columns
- Move all cards from one column to another in a single action
- Team management with roles (admin and member)
- Guest access via email one-time codes
- WYSIWYG editor with markdown shortcuts and paste-over-selection link creation for card descriptions and comments
- Card references (`#123`) that open the card, with a hover tooltip showing the referred card title
- Typographic shortcuts, ligatures, e.g.: `:check:` becomes ✅, `->` becomes →, etc.
- Fuzzy search across cards (title and description)
- Keyboard shortcuts for common actions
- Comments, with unread badges that clear when the comment thread is viewed
- File attachments
- Tags (global, color-coded, editable from project settings)
- Watcher system (get notified about cards or entire projects)
- Webhook integrations (Slack, Telegram, generic JSON)
- Email notifications via SMTP (immediate or daily digest)
- Queue-based email delivery (non-blocking, cron-powered)
- Time tracking with start/end times or manual duration entry, plus a live running-timer indicator on the card
- Built-in auto-update checker (admin only)

## Requirements

- PHP 8.1 or later
- SQLite3 extension (usually bundled with PHP)
- A web server (Apache, Nginx, or PHP's built-in server for development)

## Installation

1. Copy `index.php` to your web root (or any directory served by PHP).
2. **Copy `.htaccess` next to it too — this step is required on Apache**, not
   optional. By default the SQLite database (`tasssks.sqlite`) and `uploads/`
   are created in that same directory, and `.htaccess` is what stops Apache
   from serving them as plain downloads (it needs `mod_rewrite` and
   `AllowOverride All`). On Nginx, `.htaccess` does nothing: add the deny
   locations from [Deployment](#deployment) instead before going live.
3. Make sure the directory is writable (for the SQLite database and uploads).
   Better: point `TASSSKS_DB_FILE` and `TASSSKS_UPLOAD_DIR` at directories
   **outside the web root** before first run (see [Deployment](#deployment)).
   The database contains plaintext secrets — the SMTP password, the cron
   token, and webhook bot tokens — so a web-readable database file is a
   credential leak, not just a data leak.
4. Open it in a browser. The setup screen will ask you to create the first admin
   account, plus a one-time setup token (see First Run below).

That's it. As defense in depth, the app also writes a deny-all `.htaccess`
and an empty `index.html` into the upload directory (and into the database
directory when it is separate from the app directory) and keeps the database
file and its WAL/SHM sidecars at `0600` permissions. That does not replace
step 2 or moving the data outside the web root: Nginx ignores `.htaccess`,
and so does Apache when `AllowOverride` is off.

For development (requires [just](https://github.com/casey/just)):

```
just start
```

With a custom port:

```
just start 3000
```

Run in background:

```
just start background
```

Both options combined:

```
just start 3000 background
```

Stop the server:

```
just stop
```

Or directly:

```
php -S localhost:2020 index.php
```

In development, guest login codes are printed instead of emailed when SMTP is not configured. `just start` enables this automatically (foreground: terminal; background: `.server.log`). For a direct `php -S`, set `TASSSKS_DEV_OTP_LOG=1`:

```
TASSSKS_DEV_OTP_LOG=1 php -S localhost:2020 index.php
```

If you hit the OTP rate limit while testing, wait 15 minutes or clear the `guest_otp_codes` table. A successful guest login resets that email's counter.

## User Manual

### First Run

On first access, Tasssks shows a setup screen. Create your admin account (name, email, password). This account has full control over the application.

The setup screen also asks for a **one-time setup token**. This proves you control the server, so whoever happens to reach a fresh instance first cannot claim the admin account. On first access Tasssks writes the token to `setup-token.txt` in the same directory as the database file (`tasssks.sqlite`, or the `TASSSKS_DB_FILE` location) with `0600` permissions; read it from the server and paste it into the form. The file is deleted once setup completes. Alternatively, set the `TASSSKS_SETUP_TOKEN` environment variable to a long random value of your own before first access, and enter that instead — no token file is created in that case. If the database directory is not writable and no environment token is set, setup fails closed with an error rather than running unprotected: fix the permissions or set `TASSSKS_SETUP_TOKEN`, then reload. Existing installations that already have users are unaffected.

### Projects

Create projects from the sidebar. Each project has its own board with customizable columns. By default, new projects start with "To Do", "In Progress", and "Done". The creator is the project owner; admins can access all projects, while members only see their own (see Team below).

Add or rename columns from the project settings (gear icon in the board header).

### Cards

Click "Add card" at the bottom of any column. Choose **Top** or **Bottom** in the Position field to control where the new card lands. Cards support:

- Title (required)
- Description (Markdown)
- Tags
- File attachments
- Comments

Attachments are limited to an allowlist: JPG, PNG, GIF, WebP, PDF, TXT, CSV,
Markdown, Word/Excel/PowerPoint, OpenDocument, and ZIP. SVG and executable
file types are rejected. Downloads are served through `index.php` with project
authorization, not from a public upload URL.

### Tags

Tags are shared across the whole project. Create or assign them from a card's tag picker (`+` next to the tags). In **Project Settings → Tags**, use the pencil icon to rename a tag or change its color: every card that carries the tag updates, and nothing is detached. The `×` deletes the tag from the project and removes it from every card.

Drag cards between columns or reorder them within a column. Drag columns to reorder them.

Each column header has a menu (the `⋮` button) with two options:

- **Move all cards to...** — move every card in that column to another column at once. The
  cards keep their order and land at the top of the target column.
- **Delete column** — delete the column and all its cards.

The first column has no menu, because it cannot be deleted.

### Team

Admins can invite team members from the Account menu (Team section). Admins can access every project. Members can create their own projects and can access only the projects they own (the ones they created, or projects where they are recorded as an owner) — they cannot list, read, or modify other members' projects. There is currently no screen for adding another owner to a project; to share a board with someone else, invite them as a guest (see Guests below), or make them an admin for full access. New members set their own password and save a recovery key on first login.

### Account Settings & Timezone

Open **Account** from the user menu to change your name, email, password, and timezone. Timestamps are stored in UTC (project creation, card creation and updates, comments, API tokens) and displayed in the selected timezone. Leave the timezone on **System default** to follow your browser.

### Guests

Share a project with external collaborators by adding them in project settings. An email address is required. The guest opens the normal sign-in page, chooses **Guest? Sign in with email code**, and receives a 6-digit one-time code by email. The code expires in 10 minutes and can be used once. If the same email is invited to several projects, the guest picks a board after signing in. Guests can view the board, add cards, and post comments (but cannot modify structure or settings). Each guest browser reports its timezone once, so timestamps on shared boards are shown in the guest's local time.

From the Guests tab in project settings, you can configure:

- **Create cards** — allow guests to add cards in the first column.
- **Sort cards** — allow guests to reorder cards in the first column.
- **View time report** — allow guests to access the worked time report.

Guests can watch cards and projects to receive digest notifications.

### Watching

Click the eye icon on a project or card to watch it. Watchers receive notifications when activity occurs. You automatically watch cards you create or comment on.

### Time Tracking

Track time spent on cards. Click the stopwatch icon on any card to open the time section. Pick the date first, then the times. Three ways to log time:

- **Start/End times** — fill start time when you begin, come back later to fill end time. The duration is calculated automatically. Use the clock buttons to set the current time with one click.
- **Manual duration** — type directly in the duration field (e.g. `1h30m`, `45m`, `2h`).
- **In-progress entries** — set only a start time to mark work as ongoing. An "End" button appears in the entry list to complete it later. While it runs, the card shows a pulsing clock and the elapsed time, updated every second. The stopwatch button inside the card shows the same live elapsed time.

If the end time is earlier than the start time, it counts on the next day: `23:00 → 01:00` is 2h, and the entry is marked with `+1d`. The form stays open after saving, so you can log several entries in a row. Click the pencil icon on an entry to change its date, times, or note.

Only the author, project owners, and admins can edit or delete an entry. Entries are locked 24 hours after they are finished.

Moving a card to another column (including "Move all cards to...") stops any running timer on that card, so a forgotten timer never keeps counting after the work is done.

Time entries include the date and an optional note. View aggregated reports per project from the board header (group by card, user, or day; filter by period; export to CSV).

Guests can view time reports if enabled in project settings (Guests tab → "View time report").

### Notifications

**Webhooks** are configured per project (project settings → Webhooks tab). Three presets available:

- **Generic JSON** — POST a JSON payload to any HTTP endpoint.
- **Slack** — POST to a Slack Incoming Webhook URL. Optional message template with variables (`{{event}}`, `{{project}}`, `{{actor}}`, `{{title}}`, `{{timestamp}}`).
- **Telegram** — configured via Bot Token (from [BotFather](https://t.me/BotFather)) and Chat ID. No URL needed — the app constructs it automatically. Optional message template supported.

Each webhook can be tested, edited, enabled/disabled, or removed. Use the Edit button to change settings and Test to send a sample event.

**Email notifications** require SMTP configuration (App Settings). Choose between immediate delivery or a daily digest summary.

Both email modes are processed by cron jobs (not inline) to avoid blocking the application. See the Help section in the Account menu for cron setup instructions.

### API Tokens

Generate API tokens from the Account menu (API Tokens tab). Tokens allow external tools and agents (like Claude Code, automation scripts, etc.) to access the API on your behalf without a browser session.

Usage:

```bash
curl -H "Authorization: Bearer <your-token>" \
  "https://your-instance/?action=list_projects"
```

Bearer token auth bypasses CSRF checks — no session cookie or `X-CSRF-Token` header needed. Tokens have full access as the user who created them.

Tokens can be revoked at any time from the Account menu. The raw token is shown only once at creation — store it securely.

State-changing actions (including `check_update` and `auth_logout`) require `POST` and return `405` for other methods, with or without a token; read-only actions work over `GET`. The only exception is the cron endpoints (`send_notifications`, `send_digest`), which accept the documented sessionless `GET` when authenticated with `cron_token`.

### Health Check

The `ping` endpoint returns a simple health status. No authentication required.

```bash
curl "https://your-instance/?action=ping"
# {"status":"pong"}
```

Useful for uptime monitors and load balancer health checks.

### Recovery Key

On first login, each user receives a one-time recovery key (32 hex characters). This key can be used instead of a password if you forget it.

- The key is shown **once** — save it in a secure place (password manager, encrypted note, etc.).
- On the login screen, click "Use recovery key instead" and enter the key in place of your password.
- After a successful recovery-key login, the key is automatically rotated and a new one is shown. Save the new key.
- You can regenerate your recovery key at any time from **Account > Recovery Key** (requires your current password).

### App Settings (Admin Only)

- SMTP configuration and test
- Cron token generation (for authenticating cron requests)
- Global tag management
- **Updates** — check for new versions and apply them with one click. The app automatically checks GitHub once a day. A backup (`index.php.bak`, mode `0600`) is created before every update, next to the database file (outside the web root when the database is).

### Keyboard Shortcuts

| Shortcut    | Action                                  |
| ----------- | --------------------------------------- |
| `⌘K`        | Search cards                            |
| `⌘S`        | Save (in any form)                      |
| `N`         | Add card to first column                |
| `W`         | Watch/unwatch card or project           |
| `⌘,`        | Project settings                        |
| `A`         | Account                                 |
| `T`         | Team                                    |
| `⌘G`        | App settings                            |
| `?`         | Help                                    |
| `1`–`9`     | Open project by index (on project list) |
| `Backspace` | Back to project list (from board)       |
| `Esc`       | Cancel / close modal / clear search     |

Single-letter shortcuts work when no input is focused. On Windows/Linux, use `Ctrl` instead of `⌘`.

## Deployment

For production, use Apache or Nginx with PHP-FPM. The key security considerations:

- **Database location.** By default the SQLite file (`tasssks.sqlite`) is created in the same directory as `index.php`. Set the `TASSSKS_DB_FILE` environment variable to place it outside the web root (recommended). Make sure the path is within PHP's `open_basedir` (common on shared hosting — ask your provider if unsure). Examples:

  ```bash
  # PHP built-in server (dev)
  TASSSKS_DB_FILE=/path/to/data/tasssks.sqlite php -S localhost:2020 index.php

  # Apache (.htaccess or vhost)
  SetEnv TASSSKS_DB_FILE /var/data/tasssks.sqlite

  # Nginx + PHP-FPM (server or location block)
  fastcgi_param TASSSKS_DB_FILE /var/data/tasssks.sqlite;

  # Docker / systemd
  Environment=TASSSKS_DB_FILE=/var/data/tasssks.sqlite
  ```

  On shared hosting, a safe location is often a `private/` subdirectory inside your web root (e.g. `/home/user/web/example.com/private/tasssks.sqlite`). This directory is typically outside the web root and within `open_basedir`.

- **Setup token.** First-run setup requires a one-time token (see First Run). To supply your own instead of the generated `setup-token.txt` file next to the database, set `TASSSKS_SETUP_TOKEN` to a long random value before first access:

  ```bash
  TASSSKS_SETUP_TOKEN=$(openssl rand -hex 16) php -S localhost:2020 index.php
  ```

  The token is only checked while no users exist; you can remove the variable after setup.

- **Upload directory.** By default uploads are stored in `uploads/` next to `index.php`. Set `TASSSKS_UPLOAD_DIR` to move them outside the web root (recommended for version upgrades). Same examples as above apply:

  ```bash
  TASSSKS_UPLOAD_DIR=/var/data/tasssks-uploads php -S localhost:2020 index.php
  ```

  Direct requests to the upload directory are denied. Files are served through
  `index.php` so the project guest permission check applies. Uploads use an
  extension allowlist (raster images, PDF, text/CSV/Markdown, Office documents,
  OpenDocument files, and ZIP). SVG and executable extensions are rejected.
  If you set a custom upload directory that stays inside the web root, also
  deny that exact path in Apache/Nginx; the built-in rules only know the
  default `uploads/` name.

- **Max upload size.** Defaults to 2 MB. Override with `TASSSKS_MAX_UPLOAD_SIZE` (value in bytes):

  ```bash
  TASSSKS_MAX_UPLOAD_SIZE=10485760 php -S localhost:2020 index.php  # 10 MB
  ```

- **Session lifetime.** Login sessions persist for 1 day by default, including after the browser is closed or a mobile app is suspended. Override with `TASSSKS_SESSION_LIFETIME` (value in seconds):

  ```bash
  TASSSKS_SESSION_LIFETIME=604800 php -S localhost:2020 index.php  # 7 days
  ```

  The session cookie uses `SameSite=Lax`, so a bookmark, home-screen icon, link, or SSO redirect can open the app without losing the session. Writes still require a CSRF token.

- **HTTPS behind a reverse proxy.** Set `TASSSKS_FORCE_HTTPS=1` when TLS ends
  at a proxy, so the session cookie gets the `Secure` flag and HSTS is sent.
  Only enable it when the public request really is HTTPS; otherwise browsers
  will not send the session cookie back.

  ```bash
  TASSSKS_FORCE_HTTPS=1 php -S localhost:2020 index.php
  ```

- **Client IP behind Cloudflare.** Login and guest-OTP throttling is keyed
  by client IP (15 attempts per IP+email pair, 50 per email, and 50 per IP,
  per 15 minutes). By default the client IP is the connection's
  `REMOTE_ADDR` and proxy headers are ignored — so if the app sits behind
  Cloudflare and the origin only sees Cloudflare edge IPs, all visitors
  share one throttle bucket. If (and only if) your origin accepts traffic
  exclusively from Cloudflare, set `TASSSKS_TRUST_PROXY=cloudflare` (the
  value `1` is an alias) to key throttling by the `CF-Connecting-IP`
  header instead; an invalid header value falls back to `REMOTE_ADDR`,
  and `X-Forwarded-For` is never trusted.

  ```bash
  TASSSKS_TRUST_PROXY=cloudflare php -S localhost:2020 index.php
  # Apache: SetEnv TASSSKS_TRUST_PROXY cloudflare
  # Nginx:  fastcgi_param TASSSKS_TRUST_PROXY cloudflare;
  ```

  > **Warning:** only enable this when the origin is reachable *only*
  > through Cloudflare (for example, firewall rules allowing just
  > Cloudflare's IP ranges, or Authenticated Origin Pulls). If anyone can
  > reach the origin directly, they can send a forged `CF-Connecting-IP`
  > header to evade per-IP throttling or to get another IP throttled.

- **Deny direct file access.** The application blocks requests to SQLite files,
  WAL/SHM/journal sidecars, `.env` and variants such as `.env.local`, `.git`,
  `tests.php`, `setup-token.txt`, `.server.log`/`.server.pid`, other `*.log`/`*.pid`
  files, backup/editor files (`*.bak`, `*.orig`, `*.swp`, `*~`), and the upload
  directory internally — matched by basename, so subdirectory installs are
  covered — but that only helps for requests that reach `index.php`. Your web
  server should also enforce this as a second layer, because it serves existing
  files directly. Remember the database holds plaintext SMTP/cron/webhook
  secrets, so this layer is what stands between the internet and those
  credentials when the database sits in the web root.
- **Do not deploy `tests.php` to production.** It is a development-only file.

### Apache

A `.htaccess` file is included in the repository — copy it next to
`index.php` (see Installation step 2; skipping it leaves the database and
uploads downloadable on a default Apache setup). It routes requests through
`index.php`, blocks access to database and sensitive files, denies direct
`uploads/` requests and `tests.php`, and disables directory indexes. No extra
setup needed if your Apache has `mod_rewrite` and `AllowOverride All`. If
your host does not allow `.htaccess` overrides, move the database and uploads
outside the web root instead — there is no safe in-web-root setup without
server-level deny rules.

### Nginx

Nginx ignores `.htaccess`, so these deny locations are required, not
optional, whenever the database or uploads are inside the web root. If
Tasssks is installed in a subdirectory (e.g. `/tasssks/`), prefix the
`uploads/` location with that path; the other locations match by basename
and already cover subdirectory installs.

```nginx
location ~* \.(sqlite|sqlite3|db|sql)(-wal|-shm|-journal)?$ {
    deny all;
}

location ~* (^|/)tasssks\.sqlite {
    deny all;
}

location ~* (^|/)\.env($|[.\-_]) {
    deny all;
}

location ~* \.(bak|orig|swp|log|pid)$ {
    deny all;
}

location ~* "~$" {
    deny all;
}

location ~* (^|/)\.(htaccess|htpasswd)$ {
    deny all;
}

location ~ /\.git {
    deny all;
}

location ~* /(tests\.php|\.server\.(log|pid))$ {
    deny all;
}

location ~ /setup-token\.txt$ {
    deny all;
}

location ^~ /uploads/ {
    deny all;
}

# Keep ACME HTTP-01 challenge files reachable for certificate renewal.
location ^~ /.well-known/ {
    try_files $uri =404;
}

location ~ /\. {
    deny all;
}

location / {
    try_files $uri /index.php$is_args$args;
}
```

## Running Tests

The test suite spins up its own server on port 8089 (with a temporary database):

```
just test
```

Or directly:

```
php tests.php
```

Tests use a temporary database and clean up after themselves.

## Contributing

Contributions are welcome. Please keep these principles in mind:

1. **Single-file architecture.** All application code stays in `index.php`. This is a deliberate constraint, not a limitation to work around.

2. **No external PHP dependencies.** No Composer, no autoloaders. If you need a library, either implement the necessary logic directly or reconsider the approach.

3. **Write tests.** New features should include corresponding tests in `tests.php`. Use TDD when possible (write failing tests first, then implement).

4. **Keep it simple.** If 50 lines of straightforward code solve the problem, don't write 200 lines of abstracted code. Match the existing style.

5. **Surgical changes.** A pull request should do one thing. Don't bundle unrelated cleanups or formatting changes.

### How to Contribute

1. Fork the repository.
2. Create a feature branch.
3. Write tests for your change.
4. Implement the change (make tests pass).
5. Submit a pull request with a clear description of what and why.

### Reporting Issues

Open an issue with steps to reproduce. Include your PHP version, browser, and any relevant error messages.

## License

[O'SAASy](https://osaasy.dev/). See [LICENSE](LICENSE) for details.

In short: use it, modify it, self-host it, distribute it. Just don't offer it as a competing hosted service where the software itself is the primary value.

Designed and built by [Rogerio Taques](https://x.com/rogeriotaques), the guy behind [Use Bare](https://usebare.org?ref=Tasssks&utm_source=Tasssks&utm_media=Instance&utm_content=0.4.0).
