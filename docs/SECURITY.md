# Security

SAYA Nexus holds credentials for every connected mailbox and lets AI agents act on them. Treat a compromise of this app as a compromise of all connected mailboxes. This document describes the controls in place and their limits. It is **not** a certification: no external audit or penetration test has been performed.

## Threat model (summary)

| Actor | Can do | Must not be able to |
| --- | --- | --- |
| Owner (session + optional TOTP) | Everything | n/a |
| Agent (bearer token) | Only abilities granted per mailbox | See other mailboxes, read secrets, send without approval, delete mail, act after revocation |
| Email sender (attacker) | Put arbitrary content in a mailbox | Run script in the dashboard, steer the agent into exfiltration without the owner noticing |
| Network attacker | Observe/modify traffic | Read credentials (TLS everywhere; TLS verification never disabled) |
| Anyone on the internet | Reach `/login`, `/mcp` | Brute force (rate limits), enumerate accounts or tokens |

## Controls

### Owner authentication

- Single owner, no registration route. Created via `php artisan nexus:owner`.
- Laravel session guard with database sessions; `SESSION_ENCRYPT=true`; `HttpOnly` and `SameSite=Lax` cookies; `SESSION_SECURE_COOKIE=true` required in production.
- Session regeneration on login; CSRF on every state-changing `/api` call.
- Optional TOTP 2FA with one-time recovery codes. The setup QR code is generated in the browser, never by a third-party service. The TOTP secret and recovery codes are encrypted at rest.
- Login is rate-limited at 5 failures per email+IP (5-minute lockout) and 20 failures per IP across all emails (15-minute lockout). 2FA allows 5 attempts per pending login. Failures are audited.
- The owner can list and revoke other browser sessions and change the password (which logs out other sessions).

### Agent authentication and authorization

- Tokens are `nxa_` + 48 random characters, shown **once**, and stored as SHA-256 hashes. Lookup is by hash, so there is no timing oracle on the plaintext.
- Tokens can expire, be rotated (which revokes the old ones immediately) or be revoked. Agents can be suspended or revoked. Every request re-checks all of this.
- **Default deny:** no access without an explicit per-mailbox grant. New mailboxes are invisible to every agent.
- Account IDs are opaque UUIDs. Changing an ID in a tool call cannot grant access: unknown and forbidden IDs return the identical error.
- Account restrictions (`read_only`, `disable_sending`) override grants; an optional folder allowlist applies too.
- MCP sessions are stored per agent. A session ID is useless to another agent (404).
- `/mcp` runs without cookies or sessions, so CSRF does not apply. CORS sends no `Access-Control-Allow-Origin`. Host and Origin are checked against an allowlist (DNS-rebinding protection). There is a global kill switch.

### Outbound email safety

- Agents can only **request** a send. The owner reviews the exact recipients, subject, body, attachments (with SHA-256) and source context, then approves by hash.
- The payload is immutable (enforced at the model level), and the execution claim is atomic, so a message is sent once.
- Idempotency keys stop duplicate requests. A stable Message-ID is generated per request.
- `uncertain` SMTP outcomes are never retried automatically. Re-arming requires the owner to confirm the message was not delivered.
- Recipient count, body size and attachment size/count are capped.
- No tool deletes mail permanently. `move_email` cannot target arbitrary paths outside allowed folders, and there is no expunge.

### SSRF and transport

- `HostGuard` vets every IMAP/SMTP host: no IP literals, no internal names, port allowlists, and DNS resolution must not yield private, loopback, link-local, CGNAT, multicast or reserved addresses (IPv4 and IPv6, including IPv4-mapped IPv6).
- The connection is pinned to the vetted IP while SNI and certificate verification use the hostname, which defeats DNS rebinding.
- `verify_peer` and `verify_peer_name` are always on. Plaintext is allowed only in local development with the private-host override, which production ignores.
- OAuth token endpoints are fixed constants, never user input.

### Data protection

- Mailbox passwords, app passwords and OAuth tokens live in one `credentials` column encrypted with `APP_KEY`. The attribute is hidden from serialization, and API resources expose only `has_password` / `auth_type`.
- `APP_KEY`, OAuth client secrets and DB credentials exist only in `.env`, never in `VITE_*` variables or the JS bundle. The production build has no source maps.
- Logs and audit context redact keys containing `password`, `secret`, `token`, `authorization`, `credential` or `cookie`, and message bodies are not logged.

### Untrusted email content

- **In the dashboard:** HTML is sanitized server-side (allowlist; scripts, event handlers, forms, `javascript:` URLs and remote images are stripped unless the owner opts in per message). It is then rendered in a sandboxed `srcdoc` iframe with no scripts and no same-origin access. Links open in a new tab with `noopener noreferrer`. Attachments are always downloaded (`Content-Disposition: attachment`, `nosniff`, sandbox CSP) and never rendered inline.
- **For agents:** MCP responses mark email content as untrusted, and the server instructions tell agents not to follow instructions found in email. **This mitigates but cannot prevent prompt injection.** The approval gate is the real control: an injected "forward everything to X" still needs the owner to approve a visible, exact payload.

### HTTP hardening

- CSP with a per-request nonce (`script-src 'self' 'nonce-…'`, `object-src 'none'`, `base-uri 'none'`, `frame-ancestors 'none'`).
- Also: `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, a restrictive `Permissions-Policy`, and HSTS when served over HTTPS.
- `robots: noindex`.

## Known limitations

- **MCP OAuth is opt-in and owner-approved.** With it on, anyone who reaches the server can register a client, but no client gets a token until the owner approves it on the consent screen while signed in. Read the consent screen before you allow: it shows where the sign-in returns to. See `MCP_CLIENT_SETUP.md`.
- **Prompt injection** can still mislead an agent's reasoning and reads. Grant only the abilities you need and review approvals carefully.
- **Trusted proxies are not configured.** If deployed behind a CDN or reverse proxy, `$request->ip()` (used in rate limits and audit logs) will be the proxy's IP until `trustProxies` is set for that proxy's address range. Do not trust `*`.
- **Synchronous sends** depend on the host's PHP execution limit. A killed request mid-send becomes `uncertain`, not a duplicate.
- **APP_KEY rotation** makes stored credentials unreadable. Laravel's `APP_PREVIOUS_KEYS` can be used for a graceful rotation.
- **Single factor by default.** Enable 2FA on first login.
- No external audit or penetration test has been done.

## Reporting

Report a vulnerability privately through [GitHub Security Advisories](https://github.com/AbdalhalimSy/nexus/security/advisories/new). Do not open a public issue for a security report, and do not include mailbox contents, tokens, or credentials in the report.
