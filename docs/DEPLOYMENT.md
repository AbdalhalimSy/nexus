# Deployment

SAYA Nexus runs on PHP 8.4.1+ and MySQL or MariaDB. Build the frontend on your own machine (`npm run build:herd`) and upload `public/build`. The server does not need Node, Redis, a queue worker, or a process supervisor.

## Document root

Point the site at the `public/` directory when the host lets you choose a document root.

When the host forces the document root to be the application directory (common for a cPanel subdomain), put a root `.htaccess` above the host's PHP handler block. `deploy/root.htaccess` is a template: replace `nexus.example.com` with your HTTPS hostname, then append that block. It redirects HTTP to HTTPS, rewrites requests into `./public`, collapses a trailing slash, turns directory listings off, and denies every request if `mod_rewrite` is missing. Only `/.well-known/acme-challenge/` is left alone, so certificate renewal can write its files there.

`.env`, `.git`, `vendor/`, and `storage/` must not be reachable as URLs. After the first request, confirm that `/up` returns 200 and that `/.env` does not.

## Environment

```bash
cp .env.example .env
php artisan key:generate
```

Then set, at minimum:

| Variable | Production value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://nexus.example.com` |
| `APP_KEY` | the key you just generated; back it up with the database |
| `DB_*` | a database user that can use only this database |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_ENCRYPT` | `true` |
| `NEXUS_MCP_ALLOWED_HOSTS` | the public hostname, for example `nexus.example.com` |
| `LOG_LEVEL` | `warning` |

Restrict `.env` to the account user (`chmod 600 .env`). Losing `APP_KEY` makes every stored mailbox password unreadable.

Leave `NEXUS_ALLOW_PRIVATE_MAIL_HOSTS` unset or `false`. Production ignores it anyway.

Optional Gmail and Microsoft 365 OAuth: register redirect URIs `{APP_URL}/oauth/google/callback` and `{APP_URL}/oauth/microsoft/callback`, put the client id and secret in `.env`, then rebuild the config cache. Without them, connect those mailboxes with IMAP and an app password.

## First boot

```bash
php artisan migrate --force
php artisan nexus:owner you@example.com
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

`nexus:owner` prompts for a password. Sign in, change it if you generated a temporary one, and turn on two-factor authentication. Store the recovery codes somewhere other than the server.

Optional housekeeping cron, every 15 minutes:

```bash
cd /path/to/nexus && php artisan schedule:run
```

Use the same PHP binary that serves the site. On cPanel the account's default `php` is often older than the domain's PHP; EasyApache 8.4 is `/opt/cpanel/ea-php84/root/usr/bin/php`, and Composer must be invoked with that binary (`/usr/bin/composer` may be wired to the older one).

## Shipping an update

`scripts/deploy.sh` builds the assets locally, uploads them, and fast-forwards the server. Copy `deploy/host.env.example` to `deploy/host.env` and set the SSH host and the public URL. The script stops unless the git working tree is clean and `HEAD` matches `origin/main`.

Before it changes anything, the script writes a random file to `public/` on the server and reads it back from the public URL, so a deploy cannot go to a directory the site no longer uses. Run `scripts/deploy.sh --check` to do only that, for example after moving the site.

On the server it turns maintenance mode on, pulls, installs PHP dependencies without dev packages, runs migrations, swaps `public/build`, fixes permissions inside `public/`, rebuilds the caches, and turns maintenance mode off again if a step fails. Ship additive migrations. Back up the database before a migration that changes or drops data.

## cPanel and LiteSpeed notes

These showed up on CloudLinux with LiteSpeed and are worth checking on a similar host:

- Default ACLs can create files as `660` and directories as `771`, so the web server cannot read `public/`. `./public` needs to be `755` for directories and `644` for files. The deploy script re-applies that. Leave everything outside `public/` unreadable by other users.
- `/.well-known/acme-challenge/` is often served as files, ignoring `.htaccess`. Those two directories need their default ACL removed or renewal fails with a permission error. Do not delete them if your certificate client writes there. If you change the document root, point the certificate client's webroot at the new one too, or renewal fails without any visible error.
- Some accounts have no `rsync`. The deploy script sends the asset build as a tarball over SSH.
- If nothing sits in front of PHP, the client IP that PHP sees is the visitor. Leave Laravel's trusted proxies unset. If you later add a reverse proxy, trust only that proxy's addresses, never `*`.

## Backups

Back up the database and `.env` together. Restoring the database without the matching `APP_KEY` means typing every mailbox password again.

## Rolling back

Prefer `git revert` on `main` and a fresh deploy, so the server stays on the branch it pulls. A checked-out old commit also needs the assets built from that commit. Schema changes are not rolled back automatically.
