# Readiness Checklist

Use this before connecting real mailboxes. The boxes under "Before production" are yours to check on the host you deploy to.

## Included

- [x] Dashboard: Overview, Email Accounts, Email Explorer, Connected Agents, Permissions, Approvals, Audit Logs, Settings
- [x] Dark, light, and system theme; English plus an Arabic (RTL) starter dictionary
- [x] Generic IMAP/SMTP with an SSRF guard, IP pinning, TLS verification, and timeouts
- [x] Optional MCP OAuth 2.1 sign-in (PKCE, dynamic registration, owner consent) for hosted connectors
- [x] Gmail and Microsoft 365 OAuth adapters. They stay idle until client ids are set
- [x] Credentials encrypted at rest and omitted from the browser and from MCP responses
- [x] MCP Streamable HTTP (official PHP SDK), 20 tools, no permanent deletion
- [x] Agent identities, hashed tokens, expiry, rotation, revocation, suspension, default-deny per mailbox
- [x] Send approval: immutable payload, exact-hash approval, one send, idempotency, uncertain outcomes never retried automatically
- [x] Audit log with redaction and retention
- [x] Owner two-factor authentication (TOTP and recovery codes), session management, rate limits, and security headers

## Before production

- [ ] `php artisan test` passes on a dedicated database (`saya_nexus_testing`)
- [ ] `npm run build:herd` passes and the uploaded bundle has no source maps and no secrets
- [ ] PHP 8.4.1+ and the extensions in [shared hosting](SHARED_HOSTING_COMPATIBILITY.md) are the ones serving the site
- [ ] Outbound TLS to the mail hosts you will use succeeds from the server
- [ ] `Authorization` reaches PHP (`/mcp` without a token is JSON 401)
- [ ] Only `public/` is on the web. `/.env`, `/.git`, `/vendor`, and `/storage` are not
- [ ] `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `NEXUS_MCP_ALLOWED_HOSTS` set, `.env` mode `600`
- [ ] Database user limited to this database; migrations applied
- [ ] HTTPS certificate in place and HTTP redirected to HTTPS
- [ ] Owner password set by you, two-factor authentication on, recovery codes stored offline
- [ ] `APP_KEY` and `.env` backed up with the database, somewhere other than the server
- [ ] Google or Microsoft OAuth apps registered, if you want those buttons

## Not in this version

- [ ] A finished Arabic translation (the dictionary is a starter)
- [ ] An external security review or penetration test
