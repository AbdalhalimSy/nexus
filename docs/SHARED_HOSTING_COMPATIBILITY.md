# Shared Hosting Compatibility

SAYA Nexus is built for a normal PHP host. One CloudLinux account running LiteSpeed, PHP 8.4, and MariaDB 10.11 has run it: migrations applied, outbound TLS to Gmail and Microsoft 365 succeeded, and the `Authorization` header reached PHP. That is one host, not a promise about every provider. Check the items below on yours before you connect a real mailbox.

## What the application needs

| Requirement | Why |
| --- | --- |
| PHP **8.3+** (8.4 used in development) | Laravel 13 minimum |
| Extensions: `openssl`, `pdo_mysql`, `mbstring`, `intl`, `fileinfo`, `iconv`, `dom`, `ctype`, `tokenizer`, `xml`, `sodium` | Laravel, IMAP TLS streams, MIME handling |
| `proc_open` / `exec` | **Not required at runtime** |
| PHP IMAP extension (`ext-imap`) | **Not required.** IMAP is pure PHP (`directorytree/imapengine`) |
| MySQL 8+ or MariaDB 10.6+ with `utf8mb4` | Data, sessions, cache, MCP sessions |
| Outbound TCP to mail servers on 993 (IMAP) and 465/587 (SMTP) | Mailbox access. Many shared hosts block outbound SMTP or non-HTTP ports. This is the first thing to test |
| Outbound HTTPS to `oauth2.googleapis.com` and `login.microsoftonline.com` | Only if Gmail or Microsoft OAuth is used |
| `stream_socket_client` with TLS and `stream_context_set_option` | Connections pinned to a vetted IP |
| DNS functions `dns_get_record` / `gethostbynamel` | The SSRF guard resolves a hostname before connecting |
| Document root set to `public/`, or a rewrite that does the same | Keeps `.env`, `storage/`, and `vendor/` off the web |
| HTTPS with a valid certificate | Secure cookies, OAuth redirects, MCP bearer tokens |
| `Authorization` header passed through to PHP | MCP bearer auth. Some CGI setups strip it; `public/.htaccess` contains the usual rewrite that restores it |
| `max_execution_time` of at least 60 seconds for web requests | A send and an IMAP append happen inside one request |
| `upload_max_filesize` / `post_max_size` of at least 25M | Outbound attachments (10 MB each, 20 MB total by default) |
| Writable `storage/` and `bootstrap/cache/` | Logs, compiled views, outbound attachment uploads |
| Cron (optional) | `schedule:run` for housekeeping |

## What the application deliberately avoids

- No Node.js at runtime. Assets are prebuilt into `public/build`.
- No Redis, Memcached, queue workers, Supervisor, WebSockets, Docker, or custom ports.
- No long-lived HTTP connection. `GET /mcp` returns 405 on purpose. There is no server-push stream.
- No `exec`, `shell_exec`, or `proc_open` in application code.
- No PHP IMAP extension.

## Check these first

1. **Outbound mail ports.** If the host blocks 465, 587, or 993, the app cannot reach external mailboxes. The host's own mail server, reached by its public hostname, may still work. Test from PHP on the host, then delete the test script.
2. **Request time limits.** A slow SMTP server plus a low `max_execution_time` can kill PHP during a send. Nexus records that as `uncertain` and does not send it again on its own. The owner checks the Sent folder.
3. **Authorization header stripping** on CGI or FastCGI.
4. **Web application firewalls** (for example ModSecurity) may block JSON-RPC bodies or email HTML.
5. **File modes on CloudLinux.** A default ACL that creates files as `660` makes LiteSpeed unable to read `public/`. Directories in `public/` should be `755` and files `644`. See [Deployment](DEPLOYMENT.md).
