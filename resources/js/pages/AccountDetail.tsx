import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Loader2, PlugZap, Power, RefreshCw, Trash2, Unplug } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { AccountForm } from '@/components/AccountForm';
import { ConfirmDialog, ErrorState, FieldError, HealthDot, KeyValue, Loading, PageHeader, SectionTitle, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { formatDate, humanize, relativeTime } from '@/lib/format';
import type { AccountDetail } from '@/lib/types';

type TestResult = { ok: boolean; error?: string; inbox_messages?: number; inbox_unseen?: number; folders?: number };

export default function AccountDetailPage() {
    const { id } = useParams<{ id: string }>();
    const [params, setParams] = useSearchParams();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const [editing, setEditing] = useState(false);
    const [confirm, setConfirm] = useState<null | 'disconnect' | 'delete'>(null);
    const [deleteText, setDeleteText] = useState('');
    const [results, setResults] = useState<{ imap?: TestResult; smtp?: TestResult }>({});

    const q = useQuery({ queryKey: ['account', id], queryFn: () => api.get<{ data: AccountDetail }>(`accounts/${id}`) });
    const a = q.data?.data;

    useEffect(() => {
        if (params.get('oauth') === 'connected') {
            toast.success('Mailbox connected via OAuth. Run the connection tests to verify access.');
            params.delete('oauth');
            setParams(params, { replace: true });
        }
    }, [params, setParams]);

    const refresh = () => {
        qc.invalidateQueries({ queryKey: ['account', id] });
        qc.invalidateQueries({ queryKey: ['accounts'] });
        qc.invalidateQueries({ queryKey: ['overview'] });
    };

    const test = useMutation({
        mutationFn: (kind: 'imap' | 'smtp') => api.post<TestResult>(`accounts/${id}/test-${kind}`).then((r) => ({ kind, r })),
        onSuccess: ({ kind, r }) => {
            setResults((s) => ({ ...s, [kind]: r }));
            r.ok ? toast.success(`${kind.toUpperCase()} connection verified`) : toast.error(`${kind.toUpperCase()}: ${r.error}`);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });

    const disconnect = useMutation({
        mutationFn: () => api.post(`accounts/${id}/disconnect`),
        onSuccess: () => {
            toast.success('Credentials wiped. Pending send requests were cancelled.');
            setConfirm(null);
            refresh();
        },
        onError: (e) => toast.error(e.message),
    });

    const toggle = useMutation({
        mutationFn: (status: 'active' | 'disabled') => api.post(`accounts/${id}/enable`, { status }),
        onSuccess: refresh,
        onError: (e) => toast.error(e.message),
    });

    const destroy = useMutation({
        mutationFn: () => api.del(`accounts/${id}`, { confirm: deleteText }),
        onSuccess: () => {
            toast.success('Account deleted');
            qc.invalidateQueries({ queryKey: ['accounts'] });
            navigate('/accounts');
        },
    });

    if (q.isLoading) return <Loading />;
    if (q.error || !a) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;

    const caps = Object.entries(a.capabilities ?? {});

    return (
        <>
            <Link to="/accounts" className="mb-4 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
                <ArrowLeft className="size-3 rtl:rotate-180" /> All accounts
            </Link>
            <PageHeader
                eyebrow={`${a.provider} · ${a.auth_type}`}
                title={a.name}
                description={<span dir="ltr">{a.email_address}</span>}
                actions={
                    <>
                        <StatusBadge status={a.status} />
                        {a.provider === 'imap' ? (
                            <Button variant="outline" size="sm" onClick={() => setEditing(true)}>
                                Edit
                            </Button>
                        ) : (
                            <>
                                <Button variant="outline" size="sm" onClick={() => setEditing(true)}>
                                    Edit
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <a href={`/oauth/${a.provider}/redirect?account=${a.id}`}>
                                        <RefreshCw className="size-3.5" /> Reconnect
                                    </a>
                                </Button>
                            </>
                        )}
                    </>
                }
            />

            {a.last_error && (
                <div className="mb-6 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm">
                    <span className="font-mono text-[10px] tracking-widest text-destructive uppercase">Last error</span>
                    <p className="mt-1 break-words">{a.last_error}</p>
                </div>
            )}

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Connection tests</SectionTitle>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {(['imap', 'smtp'] as const).map((kind) => {
                                    const health = kind === 'imap' ? a.imap_health : a.smtp_health;
                                    const checked = kind === 'imap' ? a.imap_checked_at : a.smtp_checked_at;
                                    const r = results[kind];
                                    const running = test.isPending && test.variables === kind;
                                    return (
                                        <div key={kind} className="rounded-lg border p-4">
                                            <div className="flex items-center justify-between">
                                                <HealthDot health={health} label={kind} />
                                                <Button size="sm" variant="outline" disabled={!a.has_credentials || test.isPending} onClick={() => test.mutate(kind)}>
                                                    {running ? <Loader2 className="size-3.5 animate-spin" /> : <PlugZap className="size-3.5" />} Test
                                                </Button>
                                            </div>
                                            <p className="mt-3 text-xs text-muted-foreground">{checked ? `Last checked ${relativeTime(checked)}` : 'Never tested'}</p>
                                            {r?.ok && kind === 'imap' && (
                                                <p className="mt-2 text-xs">
                                                    Inbox: <span className="font-mono">{r.inbox_messages}</span> messages, <span className="font-mono">{r.inbox_unseen}</span> unread ·{' '}
                                                    <span className="font-mono">{r.folders}</span> folders
                                                </p>
                                            )}
                                            {r?.ok && kind === 'smtp' && <p className="mt-2 text-xs">Authenticated successfully. No message was sent.</p>}
                                            {r && !r.ok && <p className="mt-2 text-xs break-words text-destructive">{r.error}</p>}
                                        </div>
                                    );
                                })}
                            </div>
                            {!a.has_credentials && <p className="mt-3 text-xs text-muted-foreground">No credentials stored. Edit the account (or reconnect via OAuth) to add them.</p>}
                        </CardContent>
                    </Card>

                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Configuration</SectionTitle>
                            <dl>
                                {a.provider === 'imap' && (
                                    <>
                                        <KeyValue label="IMAP" mono>{`${a.imap_host}:${a.imap_port} · ${a.imap_encryption?.toUpperCase()}`}</KeyValue>
                                        <KeyValue label="SMTP" mono>{`${a.smtp_host}:${a.smtp_port} · ${a.smtp_encryption?.toUpperCase()}`}</KeyValue>
                                        <KeyValue label="Username" mono>{a.username || a.email_address}</KeyValue>
                                        <KeyValue label="Password">{a.has_password ? 'Stored (encrypted)' : 'Not set'}</KeyValue>
                                        {a.smtp_username && <KeyValue label="SMTP username" mono>{a.smtp_username}</KeyValue>}
                                    </>
                                )}
                                {a.auth_type === 'oauth' && <KeyValue label="OAuth tokens">{a.has_credentials ? 'Stored (encrypted), refreshed on demand' : 'Not connected'}</KeyValue>}
                                <KeyValue label="From name">{a.from_name || '—'}</KeyValue>
                                <KeyValue label="Sent folder" mono>{a.sent_folder || '—'}</KeyValue>
                                <KeyValue label="Drafts folder" mono>{a.drafts_folder || '—'}</KeyValue>
                                <KeyValue label="Created">{formatDate(a.created_at)}</KeyValue>
                            </dl>
                        </CardContent>
                    </Card>

                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle aside={<Link to="/permissions" className="text-xs text-primary hover:underline">Edit permissions</Link>}>Agents with access</SectionTitle>
                            {(a.agents ?? []).length === 0 ? (
                                <p className="text-sm text-muted-foreground">No agent can see this account. Access is denied by default.</p>
                            ) : (
                                <ul>
                                    {a.agents!.map((ag) => (
                                        <li key={ag.id} className="flex flex-wrap items-center gap-2 border-b border-dashed py-2.5 last:border-0">
                                            <Link to={`/agents/${ag.id}`} className="me-auto text-sm hover:text-primary">
                                                {ag.name}
                                            </Link>
                                            {ag.abilities.map((ab) => (
                                                <Tone key={ab} tone="muted">{humanize(ab)}</Tone>
                                            ))}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <div className="space-y-6">
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Restrictions</SectionTitle>
                            <ul className="space-y-2 text-sm">
                                <li className="flex justify-between">Read-only <Tone tone={a.restrictions.read_only ? 'info' : 'muted'}>{a.restrictions.read_only ? 'on' : 'off'}</Tone></li>
                                <li className="flex justify-between">Sending disabled <Tone tone={a.restrictions.disable_sending ? 'warning' : 'muted'}>{a.restrictions.disable_sending ? 'on' : 'off'}</Tone></li>
                                <li className="flex justify-between">Append to Sent <Tone tone="muted">{a.restrictions.save_to_sent ? 'on' : 'off'}</Tone></li>
                            </ul>
                        </CardContent>
                    </Card>
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Capabilities</SectionTitle>
                            {caps.length === 0 ? (
                                <p className="text-sm text-muted-foreground">Run the IMAP test to detect server capabilities.</p>
                            ) : (
                                <div className="flex flex-wrap gap-1.5">
                                    {caps.map(([k, v]) => (
                                        <Tone key={k} tone={v === false ? 'muted' : 'success'}>
                                            {k.replace(/_/g, ' ')}
                                            {typeof v === 'string' ? `: ${v}` : ''}
                                        </Tone>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                    <Card className="gap-0 border-destructive/25 py-0">
                        <CardContent className="space-y-3 p-5">
                            <SectionTitle>Danger zone</SectionTitle>
                            {a.status === 'active' ? (
                                <Button variant="outline" className="w-full justify-start" onClick={() => toggle.mutate('disabled')} disabled={toggle.isPending}>
                                    <Power className="size-4" /> Disable account
                                </Button>
                            ) : (
                                a.has_credentials && (
                                    <Button variant="outline" className="w-full justify-start" onClick={() => toggle.mutate('active')} disabled={toggle.isPending}>
                                        <Power className="size-4" /> Enable account
                                    </Button>
                                )
                            )}
                            {a.has_credentials && (
                                <Button variant="outline" className="w-full justify-start text-destructive" onClick={() => setConfirm('disconnect')}>
                                    <Unplug className="size-4" /> Disconnect (wipe credentials)
                                </Button>
                            )}
                            <Button variant="outline" className="w-full justify-start text-destructive" onClick={() => setConfirm('delete')}>
                                <Trash2 className="size-4" /> Delete account record
                            </Button>
                        </CardContent>
                    </Card>
                </div>
            </div>

            <Dialog open={editing} onOpenChange={setEditing}>
                <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle className="font-display text-3xl font-normal">Edit {a.name}</DialogTitle>
                    </DialogHeader>
                    <AccountForm account={a} onCancel={() => setEditing(false)} onSaved={() => { setEditing(false); refresh(); }} />
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={confirm === 'disconnect'}
                onOpenChange={(o) => !o && setConfirm(null)}
                title="Disconnect this mailbox?"
                description="Stored credentials are permanently wiped, the account is marked disconnected, and pending or approved send requests are cancelled. History is kept."
                confirmLabel="Disconnect"
                destructive
                pending={disconnect.isPending}
                onConfirm={() => disconnect.mutate()}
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
                title="Delete account record?"
                description={<>This removes the account, its drafts and its agent grants. Accounts with send history cannot be deleted — disconnect them instead. Type <code className="font-mono text-foreground">{a.email_address}</code> to confirm.</>}
                confirmLabel="Delete"
                destructive
                pending={destroy.isPending}
                onConfirm={() => destroy.mutate()}
            >
                <div>
                    <Input dir="ltr" value={deleteText} onChange={(e) => setDeleteText(e.target.value)} placeholder={a.email_address} />
                    <FieldError error={destroy.error} name="confirm" />
                </div>
            </ConfirmDialog>
        </>
    );
}
