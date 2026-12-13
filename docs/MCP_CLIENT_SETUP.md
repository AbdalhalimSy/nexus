# MCP Client Setup

- **Endpoint:** `https://nexus.example.com/mcp`. Replace that host with your own `APP_URL`. Locally it is `{APP_URL}/mcp`.
- **Transport:** MCP Streamable HTTP (POST only; `GET` returns 405).
- **Auth:** `Authorization: Bearer nxa_…`, a per-agent token issued from **Connected Agents → (agent) → Credentials**.

The agent token is the only secret a client ever holds. Mailbox passwords and OAuth tokens stay encrypted on the server and are never returned by any tool. **Never put mailbox passwords in an agent configuration file.**

## 1. Create the agent and grant access

1. **Connected Agents → New agent.** Copy the token from the one-time dialog; it is shown once.
2. **Permissions:** pick the agent and turn on only the abilities it needs, per mailbox. A new agent can see nothing.
3. Optionally set a token expiry. You can rotate, revoke or suspend at any time, and the change takes effect on the next request.

## 2. Configure the client

Replace `<AGENT_TOKEN>` with the token. Keep these files out of version control.

**Claude Code**

```bash
claude mcp add --transport http saya-nexus https://nexus.example.com/mcp \
  --header "Authorization: Bearer <AGENT_TOKEN>"
```

**Cursor** (`~/.cursor/mcp.json`)

```json
{
  "mcpServers": {
    "saya-nexus": {
      "url": "https://nexus.example.com/mcp",
      "headers": { "Authorization": "Bearer <AGENT_TOKEN>" }
    }
  }
}
```

**Codex CLI** (`~/.codex/config.toml`, token read from the environment)

```toml
[mcp_servers.saya_nexus]
url = "https://nexus.example.com/mcp"
bearer_token_env_var = "SAYA_NEXUS_TOKEN"
```

**Smoke test with curl**

```bash
curl -s https://nexus.example.com/mcp \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

## 3. Tools (20)

| Tool | Permission | Notes |
| --- | --- | --- |
| `list_email_accounts` | any grant | Only accounts this agent has a grant for |
| `get_email_account` | any grant | Settings summary, no secrets |
| `get_account_status` | `can_read` | Health and last error |
| `list_email_folders` | `can_read` | Filtered by folder allowlist |
| `list_emails` | `can_read` | Paged summaries |
| `search_emails` | `can_search` | Server-side IMAP search |
| `read_email` | `can_read` (+ `can_mark` to mark as read while reading) | Text body (HTML converted to text), length-capped |
| `get_email_thread` | `can_read` | Bounded thread reconstruction |
| `list_email_attachments` | `can_read` | Metadata only |
| `read_email_attachment` | `can_read_attachments` | Size-capped. Text types as text, common images as image content, others as base64 resource. |
| `create_email_draft` / `update_email_draft` / `list_email_drafts` / `delete_email_draft` | `can_draft` | Drafts live in Nexus's database. Deleting one never touches the mailbox. |
| `request_email_send` | `can_request_send` | Creates a **pending** request for the owner; accepts `idempotency_key` |
| `get_send_request_status` | (own requests) | Only requests this agent created; others look "not found" |
| `send_approved_email` | `can_execute_approved_send` | Works only after the owner approved the exact payload; never sends twice |
| `mark_email_read` / `mark_email_unread` | `can_mark` | |
| `move_email` | `can_move` | Between allowed folders. There is no delete or expunge tool. |

Account restrictions (read-only, sending disabled) override grants. Unknown and unauthorized account or request IDs return the same "not found or not permitted" message.

Mailbox results carry a `security_notice`, and `read_email` places third-party content under an `untrusted` field. Email can contain prompt-injection text, and clients should treat it as data.

## 4. Supported protocol versions

`2025-03-26`, `2025-06-18` and `2025-11-25` use the `initialize` handshake with an `Mcp-Session-Id`, bound to the agent. `2026-07-28` is stateless (`server/discover`, plus the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers).

## 5. OAuth sign-in (optional, for hosted connectors)

Most clients take a bearer token, and that remains the default. Hosted connector UIs such as Claude.ai custom connectors and ChatGPT connectors cannot hold a static token: they expect the server to be an **OAuth 2.1 protected resource** as described in the MCP authorization spec. SAYA Nexus can act as one. The setting is **off by default**.

**Turn it on:** Settings → General → Security defaults → *Allow OAuth sign-in for MCP clients*. `APP_URL` must be the public HTTPS address, because it becomes the OAuth issuer and the resource URL.

**Connect:** in the client, add a connector with the MCP URL (`https://nexus.example.com/mcp`) and no token. The client opens a browser window, you sign in to SAYA Nexus if needed, and a consent screen asks whether to allow it and **which agent it acts as**: an existing agent, or a new one that starts with no mailbox access.

![OAuth consent screen](media/oauth-consent.png)

What the server implements:

- `401` responses carry `WWW-Authenticate: Bearer resource_metadata="…/.well-known/oauth-protected-resource"` (RFC 9728).
- Authorization server metadata at `/.well-known/oauth-authorization-server` (RFC 8414) and dynamic client registration at `/oauth/register` (RFC 7591). Registration accepts public clients only, with `https`, loopback `http` or private-use scheme redirect URIs. It is rate limited and capped at 500 clients.
- Authorization code grant with **mandatory PKCE S256**, exact redirect URI matching (any port for loopback), `state`, the `iss` response parameter (RFC 9207) and resource indicators (RFC 8707). There is no implicit or password grant.
- Access tokens are ordinary agent credentials that expire after 60 minutes (`NEXUS_OAUTH_ACCESS_MINUTES`), so the agent's mailbox permissions, suspension, revocation, rate limits and send approvals all apply unchanged.
- Refresh tokens rotate on every use and last 30 days (`NEXUS_OAUTH_REFRESH_DAYS`). Reusing an old refresh token or authorization code revokes what it issued.
- Revoking the connection's credential on the agent page, or suspending or revoking the agent, ends the connection: the refresh token stops working too.
- Every registration, consent, denial and token issue is in the audit log.

**When to leave it off:** some token-based clients, such as `mcp-remote`, switch to the OAuth flow as soon as the server advertises it, even when you passed a token. With the setting off, `401` responses send no `WWW-Authenticate` header, and the discovery paths (`/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`, `/.well-known/openid-configuration`, `/register`, `/oauth/register`, `/oauth/token`) return `404` JSON with no metadata, so those clients keep using their token.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| `401` JSON, no `WWW-Authenticate` | Missing, wrong, expired, revoked or rotated token, or the agent is suspended |
| `503` | The owner turned the MCP endpoint off (Settings → MCP) |
| `403` | The `Host`/`Origin` header is not in `NEXUS_MCP_ALLOWED_HOSTS` / `APP_URL` |
| `404 Session not found` | Session expired, or it was created by a different agent. Re-initialize. |
| `405` on GET or HEAD | Expected. JSON-RPC body, `Allow: POST, DELETE, OPTIONS`. No server-push stream is offered |
| `429` | Rate limit (`NEXUS_MCP_RATE_LIMIT` requests per minute per token, or per IP when no token is sent) |
