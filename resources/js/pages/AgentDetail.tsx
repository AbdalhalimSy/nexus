import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, KeyRound, Loader2, Pause, Play, RotateCw, ShieldOff, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { ConfirmDialog, ErrorState, Field, FieldError, KeyValue, Loading, PageHeader, SectionTitle, StatusBadge, Tone } from '@/components/common';
import { ConnectionInstructions } from '@/components/ConnectionInstructions';
import { PermissionEditor, type MatrixAccount } from '@/components/PermissionEditor';
import { TokenReveal } from '@/components/TokenReveal';
import { ActivityRow } from '@/pages/Overview';
import { CLIENT_TYPES, TOKEN_EXPIRY_OPTIONS, expiresInDays } from '@/pages/Agents';
import { api } from '@/lib/api';
import { formatDate, relativeTime } from '@/lib/format';
import type { AgentDetail } from '@/lib/types';

export default function AgentDetailPage() {
    const { id } = useParams<{ id: string }>();
    const qc = useQueryClient();
    const navigate = useNavigate();
    const [editing, setEditing] = useState(false);
    const [form, setForm] = useState({ name: '', description: '', client_type: 'other' });
    const [token, setToken] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<null | 'rotate' | 'revoke-agent' | 'delete' | { action: 'revoke' | 'delete'; token: number; prefix: string }>(null);
    const [deleteText, setDeleteText] = useState('');
    const [expiry, setExpiry] = useState('0');

    const q = useQuery({ queryKey: ['agent', id], queryFn: () => api.get<{ data: AgentDetail }>(`agents/${id}`) });
    const matrix = useQuery({ queryKey: ['permissions'], queryFn: () => api.get<{ accounts: MatrixAccount[] }>('permissions') });
    const a = q.data?.data;

    const refresh = () => {
        qc.invalidateQueries({ queryKey: ['agent', id] });
        qc.invalidateQueries({ queryKey: ['agents'] });
        qc.invalidateQueries({ queryKey: ['permissions'] });
    };
    const tokenLifetime = expiresInDays(expiry);

    const update = useMutation({
        mutationFn: () => api.put(`agents/${id}`, { ...form, description: form.description || null }),
        onSuccess: () => {
            toast.success('Agent updated');
            setEditing(false);
            refresh();
        },
    });
    const status = useMutation({
        mutationFn: (s: 'active' | 'suspended' | 'revoked') => api.post(`agents/${id}/status`, { status: s }),
        onSuccess: (_d, s) => {
            toast.success(s === 'revoked' ? 'Agent permanently revoked' : s === 'suspended' ? 'Agent suspended' : 'Agent reactivated');
            setConfirm(null);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });
    const issue = useMutation({
        mutationFn: () => api.post<{ token: string }>(`agents/${id}/tokens`, { name: 'manual', expires_in_days: tokenLifetime }),
        onSuccess: (r) => {
            setToken(r.token);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });
    const rotate = useMutation({
        mutationFn: () => api.post<{ token: string }>(`agents/${id}/rotate`, { expires_in_days: tokenLifetime }),
        onSuccess: (r) => {
            setConfirm(null);
            setToken(r.token);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });
    const revokeToken = useMutation({
        mutationFn: (tokenId: number) => api.del(`agents/${id}/tokens/${tokenId}`),
        onSuccess: () => {
            toast.success('Credential revoked');
            setConfirm(null);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });
    const deleteToken = useMutation({
        mutationFn: (tokenId: number) => api.del(`agents/${id}/tokens/${tokenId}/record`),
        onSuccess: () => {
            toast.success('Credential deleted');
            setConfirm(null);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });
    const destroy = useMutation({
        mutationFn: () => api.del(`agents/${id}`, { confirm: deleteText }),
        onSuccess: () => {
            toast.success('Agent deleted');
            qc.invalidateQueries({ queryKey: ['agents'] });
            navigate('/agents');
        },
    });

    if (q.isLoading) return <Loading />;
    if (q.error || !a) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
    const revoked = a.status === 'revoked';

    const startEdit = () => {
        setForm({ name: a.name, description: a.description ?? '', client_type: a.client_type ?? 'other' });
        setEditing(true);
    };
    const submitEdit = (e: FormEvent) => {
        e.preventDefault();
        update.mutate();
    };

    return (
        <>
            <Link to="/agents" className="mb-4 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
                <ArrowLeft className="size-3 rtl:rotate-180" /> All agents
            </Link>
            <PageHeader
                eyebrow={`agent · ${a.client_type ?? 'other'}`}
                title={a.name}
                description={a.description ?? undefined}
                actions={
                    <>
                        <StatusBadge status={a.status} />
                        {!revoked && (
                            <Button size="sm" variant="outline" onClick={startEdit}>
                                Rename / edit
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle
                                aside={
                                    !revoked && (
                                        <div className="flex items-center gap-2">
                                            <Select value={expiry} onValueChange={setExpiry}>
                                                <SelectTrigger size="sm" className="h-8 w-40 text-xs"><SelectValue /></SelectTrigger>
                                                <SelectContent>
                                                    {TOKEN_EXPIRY_OPTIONS.map((option) => <SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>)}
                                                </SelectContent>
                                            </Select>
                                            <Button size="sm" variant="outline" onClick={() => issue.mutate()} disabled={issue.isPending}>
                                                {issue.isPending ? <Loader2 className="size-3.5 animate-spin" /> : <KeyRound className="size-3.5" />} Issue
                                            </Button>
                                            <Button size="sm" variant="outline" onClick={() => setConfirm('rotate')}>
                                                <RotateCw className="size-3.5" /> Rotate
                                            </Button>
                                        </div>
                                    )
                                }
                            >
                                Credentials
                            </SectionTitle>
                            {a.tokens.length === 0 ? (
                                <p className="text-sm text-muted-foreground">No credentials issued.</p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Prefix</TableHead>
                                            <TableHead>Created</TableHead>
                                            <TableHead>Expires</TableHead>
                                            <TableHead>Last used</TableHead>
                                            <TableHead>State</TableHead>
                                            <TableHead />
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {a.tokens.map((tk) => (
                                            <TableRow key={tk.id}>
                                                <TableCell className="font-mono text-xs" dir="ltr">{tk.prefix}…</TableCell>
                                                <TableCell className="text-xs">{formatDate(tk.created_at, { dateStyle: 'medium' })}</TableCell>
                                                <TableCell className="text-xs">{tk.expires_at ? formatDate(tk.expires_at, { dateStyle: 'medium' }) : 'Does not expire'}</TableCell>
                                                <TableCell className="text-xs">{relativeTime(tk.last_used_at)}</TableCell>
                                                <TableCell>
                                                    {tk.revoked_at ? <Tone tone="danger">revoked</Tone> : tk.valid ? <Tone tone="success">valid</Tone> : <Tone tone="muted">expired</Tone>}
                                                </TableCell>
                                                <TableCell className="text-end">
                                                    {tk.revoked_at ? (
                                                        <Button size="sm" variant="ghost" className="text-destructive" onClick={() => setConfirm({ action: 'delete', token: tk.id, prefix: tk.prefix })}>
                                                            <Trash2 className="size-3.5" /> Delete
                                                        </Button>
                                                    ) : (
                                                        <Button size="sm" variant="ghost" className="text-destructive" onClick={() => setConfirm({ action: 'revoke', token: tk.id, prefix: tk.prefix })}>
                                                            Revoke
                                                        </Button>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Mailbox permissions</SectionTitle>
                            {matrix.isLoading ? (
                                <Loading />
                            ) : (
                                <PermissionEditor agentId={a.id} accounts={matrix.data?.accounts ?? []} permissions={a.permissions} disabled={revoked} />
                            )}
                        </CardContent>
                    </Card>

                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Connection instructions</SectionTitle>
                            <ConnectionInstructions mcpUrl={a.mcp_url} />
                        </CardContent>
                    </Card>
                </div>

                <div className="space-y-6">
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Last activity</SectionTitle>
                            <dl>
                                <KeyValue label="Seen">{relativeTime(a.last_used_at)}</KeyValue>
                                <KeyValue label="IP" mono>{a.last_ip ?? '—'}</KeyValue>
                                <KeyValue label="Client" mono>{a.last_client ?? '—'}</KeyValue>
                                <KeyValue label="Created">{formatDate(a.created_at)}</KeyValue>
                            </dl>
                        </CardContent>
                    </Card>
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle aside={<Link to={`/audit?agent=${a.id}`} className="text-xs text-primary hover:underline">Full log</Link>}>Recent tool calls</SectionTitle>
                            {a.recent_activity.length === 0 ? <p className="text-sm text-muted-foreground">No activity yet.</p> : <ul>{a.recent_activity.map((e) => <ActivityRow key={e.id} entry={e} />)}</ul>}
                        </CardContent>
                    </Card>
                    <Card className="gap-0 border-destructive/25 py-0">
                        <CardContent className="space-y-3 p-5">
                            <SectionTitle>Lifecycle</SectionTitle>
                            {a.status === 'active' && (
                                <Button variant="outline" className="w-full justify-start" onClick={() => status.mutate('suspended')} disabled={status.isPending}>
                                    <Pause className="size-4" /> Suspend (temporarily block)
                                </Button>
                            )}
                            {a.status === 'suspended' && (
                                <Button variant="outline" className="w-full justify-start" onClick={() => status.mutate('active')} disabled={status.isPending}>
                                    <Play className="size-4" /> Reactivate
                                </Button>
                            )}
                            {!revoked && (
                                <Button variant="outline" className="w-full justify-start text-destructive" onClick={() => setConfirm('revoke-agent')}>
                                    <ShieldOff className="size-4" /> Revoke agent permanently
                                </Button>
                            )}
                            <Button variant="outline" className="w-full justify-start text-destructive" onClick={() => setConfirm('delete')}>
                                <Trash2 className="size-4" /> Delete agent
                            </Button>
                        </CardContent>
                    </Card>
                </div>
            </div>

            <Dialog open={editing} onOpenChange={setEditing}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle className="font-display text-3xl font-normal">Edit agent</DialogTitle>
                    </DialogHeader>
                    <form onSubmit={submitEdit} className="space-y-4">
                        <Field label="Name" htmlFor="ag-name" error={update.error} name="name">
                            <Input id="ag-name" required maxLength={120} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
                        </Field>
                        <Field label="Client">
                            <Select value={form.client_type} onValueChange={(v) => setForm({ ...form, client_type: v })}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{CLIENT_TYPES.map((c) => <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <Field label="Description" htmlFor="ag-desc" error={update.error} name="description">
                            <Textarea id="ag-desc" maxLength={500} rows={3} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
                        </Field>
                        <div className="flex justify-end gap-2">
                            <Button type="button" variant="ghost" onClick={() => setEditing(false)}>Cancel</Button>
                            <Button type="submit" disabled={update.isPending}>Save</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <TokenReveal token={token} mcpUrl={a.mcp_url} agentName={a.name} onClose={() => setToken(null)} />

            <ConfirmDialog
                open={confirm === 'rotate'}
                onOpenChange={(o) => !o && setConfirm(null)}
                title="Rotate credentials?"
                description="Every existing credential for this agent is revoked immediately and a single new one is issued. Update the agent's configuration right away."
                confirmLabel="Rotate"
                pending={rotate.isPending}
                onConfirm={() => rotate.mutate()}
            />
            <ConfirmDialog
                open={typeof confirm === 'object' && confirm?.action === 'revoke'}
                onOpenChange={(o) => !o && setConfirm(null)}
                title="Revoke this credential?"
                description={<>Requests using <code className="font-mono">{typeof confirm === 'object' && confirm ? confirm.prefix : ''}…</code> will be rejected immediately.</>}
                confirmLabel="Revoke"
                destructive
                pending={revokeToken.isPending}
                onConfirm={() => typeof confirm === 'object' && confirm && revokeToken.mutate(confirm.token)}
            />
            <ConfirmDialog
                open={typeof confirm === 'object' && confirm?.action === 'delete'}
                onOpenChange={(o) => !o && setConfirm(null)}
                title="Delete this revoked credential?"
                description={<>The record for <code className="font-mono">{typeof confirm === 'object' && confirm ? confirm.prefix : ''}…</code> is removed. This does not affect credentials that are still valid.</>}
                confirmLabel="Delete"
                destructive
                pending={deleteToken.isPending}
                onConfirm={() => typeof confirm === 'object' && confirm && deleteToken.mutate(confirm.token)}
            />
            <ConfirmDialog
                open={confirm === 'revoke-agent'}
                onOpenChange={(o) => !o && setConfirm(null)}
                title="Revoke this agent permanently?"
                description="All credentials stop working, pending and approved send requests from this agent are cancelled, and the agent can never be reactivated."
                confirmLabel="Revoke agent"
                destructive
                pending={status.isPending}
                onConfirm={() => status.mutate('revoked')}
            />
            <ConfirmDialog
                open={confirm === 'delete'}
                onOpenChange={(o) => {
                    if (!o) {
                        setConfirm(null);
                        setDeleteText('');
                        destroy.reset();
                    }
                }}
                title="Delete this agent?"
                description={<>Removes the agent, its credentials and grants. Audit entries are kept. Type <code className="font-mono text-foreground">{a.name}</code> to confirm.</>}
                confirmLabel="Delete"
                destructive
                pending={destroy.isPending}
                onConfirm={() => destroy.mutate()}
            >
                <div>
                    <Input value={deleteText} onChange={(e) => setDeleteText(e.target.value)} placeholder={a.name} />
                    <FieldError error={destroy.error} name="confirm" />
                </div>
            </ConfirmDialog>
        </>
    );
}
