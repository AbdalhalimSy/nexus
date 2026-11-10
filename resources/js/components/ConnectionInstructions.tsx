import { useState } from 'react';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { CopyField } from '@/components/common';

const PLACEHOLDER = '<AGENT_TOKEN>';

function Snippet({ code }: { code: string }) {
    const [copied, setCopied] = useState(false);
    return (
        <div className="relative">
            <pre dir="ltr" className="overflow-x-auto rounded-md border bg-muted/50 p-3 font-mono text-[12px] leading-relaxed">
                {code}
            </pre>
            <button
                type="button"
                className="absolute end-2 top-2 rounded border bg-card px-2 py-0.5 text-[10px] text-muted-foreground hover:text-foreground"
                onClick={async () => {
                    await navigator.clipboard.writeText(code).catch(() => undefined);
                    setCopied(true);
                    setTimeout(() => setCopied(false), 1200);
                }}
            >
                {copied ? 'copied' : 'copy'}
            </button>
        </div>
    );
}

/**
 * Per-client setup. The agent token is the only secret an agent ever holds —
 * mailbox passwords/OAuth tokens stay encrypted on the server.
 */
export function ConnectionInstructions({ mcpUrl, token }: { mcpUrl: string; token?: string }) {
    const tk = token ?? PLACEHOLDER;

    return (
        <div className="space-y-3">
            <div className="grid gap-2 sm:grid-cols-[7rem_1fr] sm:items-center">
                <span className="text-xs text-muted-foreground">MCP endpoint</span>
                <CopyField value={mcpUrl} />
                <span className="text-xs text-muted-foreground">Auth header</span>
                <CopyField value={`Authorization: Bearer ${tk}`} secret={!!token} />
            </div>

            <Tabs defaultValue="claude-code">
                <TabsList className="flex-wrap">
                    <TabsTrigger value="claude-code">Claude Code</TabsTrigger>
                    <TabsTrigger value="cursor">Cursor</TabsTrigger>
                    <TabsTrigger value="codex">Codex CLI</TabsTrigger>
                    <TabsTrigger value="generic">Other / curl</TabsTrigger>
                    <TabsTrigger value="oauth-only">Claude.ai · ChatGPT</TabsTrigger>
                </TabsList>
                <TabsContent value="claude-code" className="space-y-2">
                    <Snippet code={`claude mcp add --transport http saya-nexus ${mcpUrl} \\\n  --header "Authorization: Bearer ${tk}"`} />
                </TabsContent>
                <TabsContent value="cursor" className="space-y-2">
                    <p className="text-xs text-muted-foreground">Add to <code>~/.cursor/mcp.json</code> (or the project&apos;s <code>.cursor/mcp.json</code> — never commit it).</p>
                    <Snippet code={JSON.stringify({ mcpServers: { 'saya-nexus': { url: mcpUrl, headers: { Authorization: `Bearer ${tk}` } } } }, null, 2)} />
                </TabsContent>
                <TabsContent value="codex" className="space-y-2">
                    <p className="text-xs text-muted-foreground">
                        In <code>~/.codex/config.toml</code>, reading the token from an environment variable:
                    </p>
                    <Snippet code={`[mcp_servers.saya_nexus]\nurl = "${mcpUrl}"\nbearer_token_env_var = "SAYA_NEXUS_TOKEN"`} />
                    <Snippet code={`export SAYA_NEXUS_TOKEN="${tk}"`} />
                </TabsContent>
                <TabsContent value="generic" className="space-y-2">
                    <p className="text-xs text-muted-foreground">Any MCP client that supports Streamable HTTP with a custom Authorization header. Smoke test:</p>
                    <Snippet
                        code={`curl -s ${mcpUrl} \\\n  -H "Authorization: Bearer ${tk}" \\\n  -H "Content-Type: application/json" \\\n  -H "Accept: application/json, text/event-stream" \\\n  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'`}
                    />
                </TabsContent>
                <TabsContent value="oauth-only">
                    <p className="rounded-md border border-warning/40 bg-warning/5 p-3 text-xs leading-relaxed">
                        Hosted connectors such as Claude.ai custom connectors and ChatGPT connectors expect the MCP server to implement OAuth 2.1 authorization (protected-resource
                        metadata + an authorization server). SAYA Nexus currently authenticates agents with owner-issued bearer tokens only, so those hosted connectors are{' '}
                        <strong>not supported yet</strong>. Use a client that accepts a custom Authorization header (Claude Code, Cursor, Codex CLI, API-based agents).
                    </p>
                </TabsContent>
            </Tabs>
            <p className="text-[11px] text-muted-foreground">Store the token like a password. It grants only what you allow on the Permissions page, and you can rotate or revoke it at any time.</p>
        </div>
    );
}
