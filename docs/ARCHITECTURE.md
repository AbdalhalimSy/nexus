# SAYA Nexus — Architecture

SAYA Nexus is a single-owner hub that lets AI agents work with the owner's mailboxes through the Model Context Protocol (MCP), with every outbound email gated by owner approval.

## Shape

One Laravel 13 application, served by PHP-FPM (or any PHP SAPI) behind a normal web server. There are no long-running processes.

```
Browser (React SPA) ──session cookie + CSRF──▶  /api/*   (Laravel "web" middleware group)
AI agent (MCP client) ──Bearer nxa_… token──▶   /mcp     (no session, no cookies, no CSRF)
OAuth providers ──────redirect──────────────▶   /oauth/{google|microsoft}/callback
                                      │
                                      ▼
                Services: Email engine · Agents/permissions · Approvals · Audit
                                      │
                    MySQL (data, sessions, cache, MCP sessions)
                    Mail servers over IMAP (TLS) / SMTP (TLS), outbound only
```

| Layer | Technology |
| --- | --- |
| Backend | Laravel 13, PHP 8.4.1+ |
| Frontend | React 19 + TypeScript, Vite, Tailwind CSS v4, shadcn/ui, TanStack Query |
| Database | MySQL 8+ (sessions, cache and MCP sessions also live in MySQL) |
| IMAP | `directorytree/imapengine` over a custom TLS stream pinned to a vetted IP |
| SMTP | Symfony Mailer `EsmtpTransport` (Laravel's mail stack), also IP-pinned |
| MCP | Official PHP SDK `mcp/sdk` (Streamable HTTP transport) |
| Scheduler | Optional: `php artisan schedule:run` from cron. Nothing depends on it. |

Node.js is a **build-time** dependency only (`npm run build`). Production serves static files from `public/build`.

## Code map

```
app/
  Http/Controllers/Dashboard/   JSON API for the SPA (accounts, mailbox, drafts, compose, agents,
                                permissions, approvals, audit, settings, auth, OAuth)
  Http/Controllers/McpController.php   Bridges Laravel requests to the MCP SDK transport
  Http/Middleware/AuthenticateAgent.php  Bearer token → Agent, kill switch, status checks
  Http/Middleware/SecurityHeaders.php    CSP (nonce), frame/nosniff/referrer/permissions headers
  Security/HostGuard.php        SSRF guard: hostname rules, DNS vetting, port allowlists
  Security/AuditLogger.php      Audit trail with secret redaction
  Security/EmailHtmlSanitizer.php  Server-side allowlist for HTML email
  Services/Email/               MailReader (read, search, flags, move), ComposeService, MessageComposer,
                                SmtpSender, IP-pinned IMAP client, provider adapters (IMAP, Google, Microsoft)
  Services/Agents/              AgentService (lifecycle, tokens), AgentAuthenticator
  Services/Permissions/         AccessGuard (default deny), PermissionService (grants)
  Services/OAuth/               McpOAuthServer (optional OAuth sign-in for MCP clients)
  Services/Approvals/           SendRequestService, SendExecutor, PayloadCanonicalizer
  Services/MCP/                 McpServerFactory, per-agent session store, 20 tools
resources/js/                   React SPA (pages/, components/, lib/)
```

## Request flows

### Dashboard

The SPA is a single Blade shell (`resources/views/app.blade.php`) that loads the Vite bundle. All data comes from `/api/*`, which uses the session guard, `VerifyCsrfToken` (the SPA echoes the `XSRF-TOKEN` cookie as `X-XSRF-TOKEN`), and per-route rate limits. The owner can enable TOTP two-factor authentication.

### MCP

`POST /mcp` passes through `throttle:mcp`, then `AuthenticateAgent`, then `McpController`. The controller checks the Host and Origin headers against an allowlist (DNS-rebinding protection), converts the request to PSR-7 and hands it to the SDK's `StreamableHttpTransport`. The server instance is built **per request** for the authenticated agent, so tool handlers can only see that agent's grants.

Two protocol styles are served:

- **Handshake era (2025-03-26 / 2025-06-18 / 2025-11-25):** `initialize` creates an `Mcp-Session-Id`. Sessions live in the database cache store, namespaced by agent ID, so another agent presenting the same session ID gets `404 Session not found`.
- **Stateless era (2026-07-28):** each request carries `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers plus the `io.modelcontextprotocol/*` `_meta` keys. No session is kept.

`GET /mcp` returns 405 because server-initiated SSE streams aren't offered: they need long-lived connections, which shared hosting can't hold. `DELETE /mcp` ends a session.

### Email engine

Every connection goes through `HostGuard`:

1. Reject IP literals, `localhost`, single-label names and internal suffixes (`.local`, `.internal`, `.corp`, …).
2. Check the port against a per-protocol allowlist.
3. Resolve DNS and reject the host if **any** address is private, loopback, link-local, CGNAT, multicast or reserved, for both IPv4 and IPv6.
4. Connect to the vetted IP while keeping the hostname for SNI and certificate verification. Because the socket uses the vetted IP, DNS rebinding between the check and the connect has no effect.

TLS peer verification is always on. Plaintext (`encryption: none`) is refused unless private hosts are allowed for local development, which is never honoured when `APP_ENV=production`. Connect, read and SMTP timeouts come from `NEXUS_MAIL_TIMEOUT`.

Provider adapters:

- **Generic IMAP/SMTP:** password or app password.
- **Google:** OAuth 2.0 authorization-code flow with PKCE and state, then XOAUTH2 over IMAP/SMTP.
- **Microsoft 365:** the same flow against the Microsoft identity platform, also XOAUTH2.

Access tokens are refreshed on demand. Credentials and tokens are stored in a single `credentials` column using Laravel's `encrypted:array` cast (AES-256 with `APP_KEY`). That column is never serialized.

### Send approval

```
agent: request_email_send ─▶ pending ──owner approves exact hash──▶ approved ──execute──▶ sending ─▶ sent
                                 │                                    ▲                    ├─▶ failed     (owner can re-arm → approved)
                                 └─▶ rejected / expired               │                    └─▶ uncertain  (owner must confirm "not delivered" to re-arm)
```

- **Immutable payload:** the payload is canonical JSON with a SHA-256 `payload_hash`. The model throws `ImmutablePayloadException` if the payload or hash changes after creation.
- **Exact approval:** the owner approves by submitting the hash they reviewed. A mismatch is rejected, and `approved_payload_hash` must equal `payload_hash` for the request to execute.
- **Single send:** `approved → sending` is a conditional `UPDATE … WHERE status='approved'`. Only one caller can claim it, and others receive the current state without sending.
- **Idempotency:** `(idempotency_scope, idempotency_key)` is unique. Replaying a key with the same payload returns the existing request (`replayed: true`); a different payload is refused.
- **Stable Message-ID:** generated at request time and unique in the database.
- **Uncertain outcomes:** if the connection drops after the message body was handed to SMTP, the status becomes `uncertain`. It is never retried automatically, and re-arming requires the owner to confirm the message was not delivered. `failed` is used only when the failure happened before the body was handed over.
- **Agent execution:** `send_approved_email` needs the separate `can_execute_approved_send` permission and only works on requests the owner has already approved.

### Permissions

`AccessGuard` grants nothing unless an explicit `agent_account_permissions` row exists for an **active** agent and an **enabled** account. Abilities:

- `can_read`, `can_search`, `can_draft`, `can_request_send`, `can_execute_approved_send`, `can_mark`, `can_move`, `can_read_attachments`
- an optional folder allowlist

Account restrictions (`read_only`, `disable_sending`) override grants. MCP tools take an opaque account UUID. Unknown and forbidden IDs produce the same error, so trying other IDs reveals nothing.

### Audit

`App\Security\AuditLogger` records owner actions, agent tool calls, auth events and security events with outcome and severity. Context keys containing `password`, `secret`, `token`, `authorization`, `credential` or `cookie` are redacted, and message bodies are never logged. Retention (`audit_retention_days`, default 180) is enforced by `nexus:housekeeping`.

## No background work by design

| Concern | How it works without workers |
| --- | --- |
| Sending | Happens synchronously in the approve/send request (bounded by timeouts) |
| Token refresh | On demand before IMAP/SMTP use |
| Approval expiry and stuck sends | `SendRequestService::sweep()` runs during the overview, approvals list and send-status/send MCP calls. It expires stale requests and flags long-running `sending` rows as `uncertain`. |
| Session GC | Laravel's session lottery; MCP sessions expire via cache TTL |
| Audit retention, expired cache rows, orphaned upload files | `nexus:housekeeping` only. Run it from cron (`schedule:run`) or by hand. Without it the app works but these tables slowly grow. |
