import { useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Bot, Loader2, Plus } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { EmptyState, ErrorState, Field, Loading, PageHeader, StatusBadge } from '@/components/common';
import { TokenReveal } from '@/components/TokenReveal';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { Agent } from '@/lib/types';

export const CLIENT_TYPES = [
    { value: 'claude', label: 'Claude' },
    { value: 'codex', label: 'Codex' },
    { value: 'cursor', label: 'Cursor' },
    { value: 'grok', label: 'Grok' },
    { value: 'chatgpt', label: 'ChatGPT' },
    { value: 'other', label: 'Other' },
];

export const TOKEN_EXPIRY_OPTIONS = [
    { value: '0', label: 'Does not expire' },
    { value: '7', label: '7 days' },
    { value: '30', label: '30 days' },
    { value: '90', label: '90 days' },
    { value: '365', label: '1 year' },
    { value: 'default', label: 'Account default' },
];

export function expiresInDays(value: string): number | undefined {
    return value === 'default' ? undefined : Number(value);
}

export default function AgentsPage() {
    const { t } = useI18n();
    const { me } = useAuth();
    const qc = useQueryClient();
    const navigate = useNavigate();
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState({ name: '', description: '', client_type: 'claude', expiry: '0' });
    const [issued, setIssued] = useState<{ token: string; agent: Agent } | null>(null);
    const q = useQuery({ queryKey: ['agents'], queryFn: () => api.get<{ data: Agent[] }>('agents') });

    const create = useMutation({
        mutationFn: () => api.post<{ data: Agent; token: string }>('agents', {
            name: form.name,
            client_type: form.client_type,
            description: form.description || null,
            expires_in_days: expiresInDays(form.expiry),
        }),
        onSuccess: (res) => {
            setOpen(false);
            setForm({ name: '', description: '', client_type: 'claude', expiry: '0' });
            setIssued({ token: res.token, agent: res.data });
            qc.invalidateQueries({ queryKey: ['agents'] });
        },
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        create.mutate();
    };

    return (
        <>
            <PageHeader
                eyebrow="MCP clients"
                title={t('Connected agents')}
                description="Each agent has its own identity, credentials, and per-account permissions. A new agent can see nothing until you grant access."
                actions={
                    <Button onClick={() => setOpen(true)}>
                        <Plus className="size-4" /> {t('New agent')}
                    </Button>
                }
            />

            <Dialog open={open} onOpenChange={(o) => { setOpen(o); if (!o) create.reset(); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle className="font-display text-3xl font-normal">New agent</DialogTitle>
                        <DialogDescription>A bearer credential is issued immediately. Mailbox access is granted separately.</DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submit} className="space-y-4">
                        <Field label="Name" htmlFor="agent-name" error={create.error} name="name">
                            <Input id="agent-name" required maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Claude Code — laptop" autoFocus />
                        </Field>
                        <Field label="Client" error={create.error} name="client_type">
                            <Select value={form.client_type} onValueChange={(v) => setForm({ ...form, client_type: v })}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{CLIENT_TYPES.map((c) => <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <Field label="Token expiry" error={create.error} name="expires_in_days">
                            <Select value={form.expiry} onValueChange={(v) => setForm({ ...form, expiry: v })}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {TOKEN_EXPIRY_OPTIONS.map((option) => <SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label="Description (optional)" htmlFor="agent-desc" error={create.error} name="description">
                            <Textarea id="agent-desc" maxLength={500} rows={3} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
                        </Field>
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>Cancel</Button>
                            <Button type="submit" disabled={create.isPending}>
                                {create.isPending && <Loader2 className="size-4 animate-spin" />} Create agent
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <TokenReveal
                token={issued?.token ?? null}
                agentName={issued?.agent.name}
                mcpUrl={me?.app.mcp_url ?? ''}
                onClose={() => {
                    const id = issued?.agent.id;
                    setIssued(null);
                    if (id) navigate(`/agents/${id}`);
                }}
            />

            {q.isLoading ? (
                <Loading />
            ) : q.error ? (
                <ErrorState error={q.error} onRetry={() => q.refetch()} />
            ) : q.data!.data.length === 0 ? (
                <EmptyState
                    icon={<Bot className="size-8" strokeWidth={1.25} />}
                    title="No agents yet"
                    description="Create an agent for each AI client (Claude Code, Codex, Cursor…) so access can be scoped and revoked individually."
                    action={<Button onClick={() => setOpen(true)}><Plus className="size-4" /> {t('New agent')}</Button>}
                />
            ) : (
                <div className="rise overflow-hidden rounded-lg border bg-card">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Agent</TableHead>
                                <TableHead>Client</TableHead>
                                <TableHead className="text-end">Accounts</TableHead>
                                <TableHead className="text-end">Live tokens</TableHead>
                                <TableHead>Last activity</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {q.data!.data.map((a) => (
                                <TableRow key={a.id}>
                                    <TableCell>
                                        <Link to={`/agents/${a.id}`} className="block hover:text-primary">
                                            <span className="block font-medium">{a.name}</span>
                                            {a.description && <span className="block max-w-xs truncate text-xs text-muted-foreground">{a.description}</span>}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-sm capitalize">{a.client_type ?? '—'}</TableCell>
                                    <TableCell className="text-end font-mono">{a.accounts_count ?? 0}</TableCell>
                                    <TableCell className="text-end font-mono">{a.active_tokens_count ?? 0}</TableCell>
                                    <TableCell className="text-sm">
                                        {relativeTime(a.last_used_at)}
                                        {a.last_client && <span className="block truncate font-mono text-[10px] text-muted-foreground">{a.last_client}</span>}
                                    </TableCell>
                                    <TableCell><StatusBadge status={a.status} /></TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </>
    );
}
