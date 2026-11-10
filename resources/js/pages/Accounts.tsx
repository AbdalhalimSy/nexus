import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { Mail, Plus, Server } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { AccountForm, useProviders } from '@/components/AccountForm';
import { EmptyState, ErrorState, Field, HealthDot, Loading, PageHeader, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { Account } from '@/lib/types';
import { cn } from '@/lib/utils';

const providerLabel: Record<string, string> = { imap: 'IMAP / SMTP', gmail: 'Gmail', microsoft: 'Microsoft 365' };

function AddAccountDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (o: boolean) => void }) {
    const providers = useProviders();
    const navigate = useNavigate();
    const [mode, setMode] = useState<string | null>(null);
    const [oauthName, setOauthName] = useState('');

    useEffect(() => {
        if (!open) {
            setMode(null);
            setOauthName('');
        }
    }, [open]);

    const selected = providers.data?.providers.find((p) => p.key === mode);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="font-display text-3xl font-normal">Connect a mailbox</DialogTitle>
                    <DialogDescription>New accounts are denied to every agent until you explicitly grant access on the Permissions page.</DialogDescription>
                </DialogHeader>

                {!mode && (
                    <div className="grid gap-3 sm:grid-cols-3">
                        {(providers.data?.providers ?? []).map((p) => (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => setMode(p.key)}
                                disabled={p.oauth && !p.configured}
                                className={cn(
                                    'group rounded-lg border p-4 text-start transition-colors',
                                    p.oauth && !p.configured ? 'cursor-not-allowed opacity-50' : 'hover:border-primary/50 hover:bg-accent/40',
                                )}
                            >
                                {p.key === 'imap' ? <Server className="mb-3 size-5 text-primary" /> : <Mail className="mb-3 size-5 text-primary" />}
                                <p className="font-medium">{p.label}</p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {p.key === 'imap' ? 'Any provider with IMAP + SMTP and a password or app password.' : p.configured ? 'Sign in with OAuth 2.0 (PKCE).' : 'OAuth client not configured on this server.'}
                                </p>
                            </button>
                        ))}
                    </div>
                )}

                {mode === 'imap' && (
                    <AccountForm
                        onCancel={() => setMode(null)}
                        onSaved={(a) => {
                            onOpenChange(false);
                            navigate(`/accounts/${a.id}`);
                        }}
                    />
                )}

                {selected?.oauth && (
                    <div className="space-y-4">
                        <Field label="Display name (optional)" htmlFor="oauth_name">
                            <Input id="oauth_name" maxLength={120} value={oauthName} onChange={(e) => setOauthName(e.target.value)} placeholder={`${selected.label} mailbox`} />
                        </Field>
                        <p className="text-sm text-muted-foreground">
                            You will be redirected to {selected.label} to grant mailbox access (IMAP/SMTP scopes). Tokens are stored encrypted and refreshed on demand.
                        </p>
                        <div className="flex justify-end gap-2">
                            <Button variant="ghost" onClick={() => setMode(null)}>
                                Back
                            </Button>
                            <Button asChild>
                                <a href={`/oauth/${selected.key}/redirect${oauthName ? `?name=${encodeURIComponent(oauthName)}` : ''}`}>Continue to {selected.label}</a>
                            </Button>
                        </div>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function AccountsPage() {
    const { t } = useI18n();
    const [params, setParams] = useSearchParams();
    const [open, setOpen] = useState(params.get('new') === '1');
    const q = useQuery({ queryKey: ['accounts'], queryFn: () => api.get<{ data: Account[] }>('accounts') });

    useEffect(() => {
        const err = params.get('oauth_error');
        if (err) {
            toast.error(err);
            params.delete('oauth_error');
            setParams(params, { replace: true });
        }
    }, [params, setParams]);

    return (
        <>
            <PageHeader
                eyebrow="Mailboxes"
                title={t('Email accounts')}
                description="Connected mailboxes, their health, capabilities, and owner-level restrictions. Credentials are encrypted at rest and never leave the server."
                actions={
                    <Button onClick={() => setOpen(true)}>
                        <Plus className="size-4" /> {t('Add account')}
                    </Button>
                }
            />
            <AddAccountDialog
                open={open}
                onOpenChange={(o) => {
                    setOpen(o);
                    if (!o && params.get('new')) {
                        params.delete('new');
                        setParams(params, { replace: true });
                    }
                }}
            />

            {q.isLoading ? (
                <Loading />
            ) : q.error ? (
                <ErrorState error={q.error} onRetry={() => q.refetch()} />
            ) : q.data!.data.length === 0 ? (
                <EmptyState
                    title={t('Nothing here yet')}
                    description="Add an IMAP/SMTP mailbox, or connect Gmail / Microsoft 365 if OAuth clients are configured."
                    action={<Button onClick={() => setOpen(true)}><Plus className="size-4" /> {t('Add account')}</Button>}
                />
            ) : (
                <div className="rise overflow-hidden rounded-lg border bg-card">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Account</TableHead>
                                <TableHead>Provider</TableHead>
                                <TableHead>Health</TableHead>
                                <TableHead>Restrictions</TableHead>
                                <TableHead className="text-end">Agents</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {q.data!.data.map((a) => (
                                <TableRow key={a.id} className="cursor-pointer">
                                    <TableCell>
                                        <Link to={`/accounts/${a.id}`} className="block hover:text-primary">
                                            <span className="block font-medium">{a.name}</span>
                                            <span className="block text-xs text-muted-foreground">{a.email_address}</span>
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {providerLabel[a.provider] ?? a.provider}
                                        <span className="block font-mono text-[10px] text-muted-foreground uppercase">{a.auth_type}</span>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-col gap-1">
                                            <HealthDot health={a.imap_health} label="imap" />
                                            <HealthDot health={a.smtp_health} label="smtp" />
                                        </div>
                                        {a.imap_checked_at && <span className="text-[10px] text-muted-foreground">checked {relativeTime(a.imap_checked_at)}</span>}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {a.restrictions.read_only && <Tone tone="info">read-only</Tone>}
                                            {a.restrictions.disable_sending && <Tone tone="warning">no send</Tone>}
                                            {!a.restrictions.read_only && !a.restrictions.disable_sending && <span className="text-xs text-muted-foreground">—</span>}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-end font-mono text-sm">{a.agents_count ?? 0}</TableCell>
                                    <TableCell>
                                        <StatusBadge status={a.status} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </>
    );
}
