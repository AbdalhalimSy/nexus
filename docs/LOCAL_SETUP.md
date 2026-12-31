# Local Setup

Tested on macOS with Laravel Herd (PHP 8.4), MySQL 9 and Node 22+. Any PHP 8.4.1+ with the extensions below works.

## Just want to look around?

`docker compose -f docker/demo/compose.yaml up --build` starts a throwaway demo with MySQL, a GreenMail test mail server and fictional data (see the README). The database and mailboxes reset on every start. The rest of this page is for a real local install.

## Requirements

- PHP 8.4.1+ with `openssl`, `pdo_mysql`, `mbstring`, `intl`, `fileinfo`, `iconv`, `dom`, `sodium`, `curl`
- Composer 2
- MySQL 8+ or MariaDB 10.6+
- Node.js 20+ and npm (build only)

## Install

```bash
composer install
cp .env.example .env
php artisan key:generate

mysql -uroot -e "CREATE DATABASE saya_nexus CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate

php artisan nexus:owner you@example.com --name="Your Name"   # prompts for a password

npm ci
npm run build:herd      # typecheck + production build into public/build
```

There is no public registration. `nexus:owner` creates the single owner. Run it again with `--reset` to reset the password, and add `--disable-2fa` to remove two-factor authentication if you lose your authenticator.

## Run

Pick one:

- **Herd:** `herd link nexus`, then open `http://nexus.test`. Add `nexus.test` to `NEXUS_MCP_ALLOWED_HOSTS` and set `APP_URL` to match.
- **Built-in server:** `php artisan serve --host=127.0.0.1 --port=8020`, then open `http://127.0.0.1:8020`. Stop it with Ctrl-C when done.

For frontend work, `npm run dev` gives hot reload. Stop it before testing the production build.

Local MCP endpoint: `{APP_URL}/mcp`, for example `http://127.0.0.1:8020/mcp`.

## Connecting a mailbox locally

Real providers (Gmail, Outlook, Fastmail, your host's IMAP) work from localhost as long as they are reachable over TLS.

To test without a real mailbox, run a local IMAP/SMTP server such as Mailpit (SMTP) or Dovecot (IMAP). Then set:

```
NEXUS_ALLOW_PRIVATE_MAIL_HOSTS=true
```

This is honoured only when `APP_ENV` is not `production`. It permits loopback/private addresses and plaintext (choose encryption "none" for the account). If your test server listens on non-standard ports, list them too, for example for [GreenMail](https://greenmail-mail-test.github.io/greenmail/) on its default test ports:

```
NEXUS_DEV_MAIL_PORTS=3143,3025
```

Use the IP literal `127.0.0.1` (or `localhost`) as the host. **Never send to real recipients from development.** Point SMTP at a capture server like Mailpit.

To add several IMAP mailboxes at once, put one address per line in a file and run:

```bash
scripts/import-mailboxes.sh --host mail.example.com addresses.txt
```

The script prompts for passwords in the terminal and passes them to `php artisan nexus:import-mailboxes` on stdin. They are not written to disk and not placed in the command arguments. You can also add the accounts one by one in the dashboard.

## Tests

The tests run against a **separate** database so they never touch your data:

```bash
mysql -uroot -e "CREATE DATABASE saya_nexus_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan test
```

`tests/TestCase.php` refuses to run unless the connection is `saya_nexus_testing`, because `RefreshDatabase` wipes it. SMTP is mocked in every test, so no network connection or email is ever made.

| Suite | Covers |
| --- | --- |
| `Unit/HostGuardTest` | Private/reserved ranges, IP literals, internal names, DNS-rebinding, port allowlist, IP pinning |
| `Unit/PinnedImapConnectionTest` | IMAP dials the vetted IP and verifies the certificate against the hostname |
| `Feature/DashboardSecurityTest` | API auth, login, rate limiting, credential encryption at rest and non-exposure, SSRF and plaintext rejection, security headers |
| `Feature/McpEndpointTest` | 401 without token, handshake + 20 tools, cross-agent session isolation, default deny, uniform not-found, per-ability enforcement, read-only override, token rotation/suspension/revocation, hashed tokens, kill switch, Host allowlist |
| `Feature/SendApprovalTest` | Pending by default, idempotent replay/conflict, exact-hash approval, immutability, exactly-once send, uncertain never auto-retried, rejection, unique Message-ID |
| `Feature/MailboxImportTest` | Password encryption, update-in-place, and the import command refusing empty input |

## Optional: scheduler

`php artisan schedule:run` (or `php artisan nexus:housekeeping` directly) prunes old audit rows, expired cache rows and orphaned upload files. Nothing else depends on it.
