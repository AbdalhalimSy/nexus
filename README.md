# SAYA Nexus

[![CI](https://github.com/AbdalhalimSy/nexus/actions/workflows/ci.yml/badge.svg)](https://github.com/AbdalhalimSy/nexus/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/AbdalhalimSy/nexus?color=b07a2c)](https://github.com/AbdalhalimSy/nexus/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-b07a2c)](LICENSE)
[![MCP](https://img.shields.io/badge/MCP-server-b07a2c)](https://modelcontextprotocol.io)

**Let AI agents work in your inbox without giving them your password.**

Self-hosted hub that connects your mailboxes to AI agents over the [Model Context Protocol](https://modelcontextprotocol.io), with explicit per-mailbox permissions and your approval on every outbound email.

Each installation has one owner. There is no signup page. You create that owner from the command line, connect your own mailboxes, and issue a separate token for each agent.

Laravel 13 · React 19 · Tailwind/shadcn · MySQL or MariaDB · official PHP MCP SDK. A production server needs PHP and MySQL only: no Node runtime, Redis, queue workers, or WebSockets.

![SAYA Nexus overview](docs/media/overview.png)

## Try it in one command

```bash
git clone https://github.com/AbdalhalimSy/nexus.git && cd nexus
docker compose -f docker/demo/compose.yaml up --build
```

Open <http://localhost:8080> and sign in as `maya@fernhill.studio` / `Fernhill-demo-2026`. The demo starts two fictional mailboxes and three agents that have already read mail, drafted replies and asked to send. Approve one and watch it go out. All mail stays inside a local test server and is never delivered. Stop with `Ctrl+C`; `docker compose -f docker/demo/compose.yaml down` removes everything. The demo is for trying the app, not for production.

## Why SAYA Nexus

Giving an AI agent your email password, or a full-access OAuth grant, means trusting it with everything in your inbox and the power to send as you. SAYA Nexus sits in between:

- **Nothing leaves without you.** Agents can draft and *request* a send. You see the exact message (recipients, headers, body, attachments) and approve it. The approval is bound to a hash of that payload, so the agent cannot change a word after you click.
- **Least privilege, per mailbox.** Eight separate abilities (read, search, attachments, draft, request send, send approved, mark, move) and an optional folder allowlist for each agent and each mailbox. A new agent can see nothing.
- **One hub, many agents.** Claude Desktop, Claude.ai, ChatGPT, Codex, Cursor or your own scripts each get their own revocable credential: a bearer token, or OAuth sign-in that you approve. Suspend one agent without touching the others.
- **A record you can read.** Every tool call, denial, approval and send is logged with the agent, mailbox, IP and outcome. Secrets and message bodies are never written to the log.
- **Your server, your data.** Mail is read live over IMAP. Nexus stores only drafts, send requests and the audit log. Credentials are encrypted at rest and never returned to the browser or to an agent. It runs on ordinary shared hosting.

![How SAYA Nexus works: agents talk to Nexus, only Nexus talks to your mail](docs/media/how-it-works.png)

### Review and approve what an agent wants to send

![An agent's reply waits for approval, then is sent](docs/media/approve-flow.gif)

### Browse every connected mailbox in one place

![Unified inbox and message reader](docs/media/explorer.gif)

### Decide exactly what each agent may do

![Granting an agent one more ability](docs/media/permissions.gif)

## What you can do

- Connect generic IMAP/SMTP mailboxes, plus Gmail and Microsoft 365 when you configure OAuth.
- Give each agent its own token and turn on only the abilities it needs, per mailbox. A new agent can see nothing.
- Connect Claude.ai, ChatGPT and other hosted connectors with optional OAuth sign-in: you approve each connection and pick the agent it acts as.
- Let an agent read, search, draft, and request a send. Sending waits until you approve that exact message.
- Keep an audit log of owner actions and agent tool calls. Mailbox passwords stay encrypted and are never returned to the browser or to an agent.

<details>
<summary><strong>More screenshots</strong></summary>

| | |
| --- | --- |
| ![Approval review](docs/media/approval-review.png) | ![Approvals queue](docs/media/approvals.png) |
| Exact payload review, bound to its hash | Approval queue |
| ![Email explorer](docs/media/explorer.png) | ![Permission matrix](docs/media/permissions.png) |
| Live email explorer with threads | Permission matrix |
| ![Agent detail](docs/media/agent-detail.png) | ![Audit log](docs/media/audit.png) |
| Agent credentials and recent tool calls | Audit log with denied calls |
| ![Connected agents](docs/media/agents.png) | ![Dark mode](docs/media/overview-dark.png) |
| Connected agents | Dark mode |

All names, companies and messages in these screenshots are fictional.

</details>

## Requirements

- PHP 8.3+ (8.4 used in development) with `openssl`, `pdo_mysql`, `mbstring`, `intl`, `fileinfo`, `iconv`, `dom`, `sodium`, `curl`
- Composer 2
- MySQL 8+ or MariaDB 10.6+
- Node.js 20+ only on the machine that builds the frontend

The web server must be able to open outbound TLS connections to your mail hosts (IMAP 993, SMTP 465 or 587).

## Quick start

```bash
git clone https://github.com/AbdalhalimSy/nexus.git
cd nexus
composer install
cp .env.example .env
php artisan key:generate
mysql -uroot -e "CREATE DATABASE saya_nexus CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate
php artisan nexus:owner you@example.com
npm ci && npm run build:herd
php artisan serve --host=127.0.0.1 --port=8020
```

Dashboard: `http://127.0.0.1:8020` · MCP endpoint: `http://127.0.0.1:8020/mcp`

`nexus:owner` prompts for a password. Run the test suite against its own database before you point this at real mail. See [local setup](docs/LOCAL_SETUP.md).

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Local setup and tests](docs/LOCAL_SETUP.md)
- [MCP client setup](docs/MCP_CLIENT_SETUP.md), including optional OAuth sign-in
- [Security](docs/SECURITY.md)
- [Shared hosting](docs/SHARED_HOSTING_COMPATIBILITY.md)
- [Deployment](docs/DEPLOYMENT.md)

## MCP in one minute

Create an agent in the dashboard, copy the token once, and send it as a bearer token:

```bash
curl -s https://nexus.example.com/mcp \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

Clients that accept a custom `Authorization` header work out of the box. Hosted connectors that only offer OAuth sign-in (Claude.ai, ChatGPT) work once you turn on **OAuth sign-in for MCP clients** in Settings: you approve each connection on a consent screen and choose which agent it acts as. Details and the tool list are in [MCP client setup](docs/MCP_CLIENT_SETUP.md).

## Security

Mailbox credentials and agent tokens are secrets. Read [Security](docs/SECURITY.md) before you expose an install to the internet. Report a vulnerability privately through [GitHub Security Advisories](https://github.com/AbdalhalimSy/nexus/security/advisories/new).

## License

[MIT](LICENSE)
