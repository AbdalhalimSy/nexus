import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { ArrowUpRight, ShieldAlert } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { EmptyState, ErrorState, HealthDot, Loading, PageHeader, SectionTitle, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { Account, AuditEntry } from '@/lib/types';
import { cn } from '@/lib/utils';

interface OverviewData {
    stats: {
        accounts_total: number;
        accounts_healthy: number;
        accounts_error: number;
        agents_active: number;
        agents_recent: number;
        approvals_pending: number;
        sends_uncertain: number;
        sent_7d: number;
        denied_24h: number;
    };
    accounts: Account[];
    pending_approvals: { id: string; summary: string; agent: string | null; account: string | null; created_at: string }[];
    recent_activity: AuditEntry[];
    security_alerts: AuditEntry[];
}

function Stat({ label, value, sub, tone, to, delay }: { label: string; value: number; sub?: string; tone?: 'warn' | 'danger'; to?: string; delay: number }) {
    const body = (
        <div className="rise group relative h-full rounded-lg border bg-card p-5 transition-colors hover:border-primary/40" style={{ animationDelay: `${delay}ms` }}>
            <p className="font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">{label}</p>
            <p className={cn('mt-3 font-display text-5xl leading-none tabular-nums', tone === 'warn' && value > 0 && 'text-warning', tone === 'danger' && value > 0 && 'text-destructive')}>
                {value}
            </p>
            {sub && <p className="mt-2 text-xs text-muted-foreground">{sub}</p>}
            {to && <ArrowUpRight className="absolute end-4 top-4 size-4 text-primary opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100 rtl:-scale-x-100" />}
        </div>
    );
    return to ? <Link to={to}>{body}</Link> : body;
}

export function ActivityRow({ entry }: { entry: AuditEntry }) {
    return (
        <li className="flex items-start gap-3 border-b border-dashed py-2.5 text-sm last:border-0">
            <span
                className={cn(
                    'signal-dot mt-1.5 shrink-0 bg-current',
                    entry.outcome === 'success' ? 'text-success' : entry.outcome === 'denied' ? 'text-destructive' : 'text-warning',
                )}
            />
            <div className="min-w-0 flex-1">
                <p className="truncate">
                    <span className="text-muted-foreground">{entry.actor_type === 'agent' ? entry.agent?.name ?? 'agent' : entry.actor_type}</span>{' '}
                    <span className="font-mono text-xs">{entry.action}</span>
                </p>
                {entry.account && <p className="truncate text-xs text-muted-foreground">{entry.account}</p>}
            </div>
            <time className="shrink-0 font-mono text-[11px] text-muted-foreground">{relativeTime(entry.created_at)}</time>
        </li>
    );
}

export default function OverviewPage() {
    const { t } = useI18n();
    const { me } = useAuth();
    const q = useQuery({ queryKey: ['overview'], queryFn: () => api.get<OverviewData>('overview'), refetchInterval: 60_000 });

    if (q.isLoading) return <Loading />;
    if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
    const d = q.data!;
    const s = d.stats;

    return (
        <>
            <PageHeader
                eyebrow={new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric' }).format(new Date())}
                title={t('Overview')}
                description={<>Signed in as {me?.user?.name}. Everything below reflects live data from this installation.</>}
                actions={
                    <Button variant="outline" size="sm" onClick={() => q.refetch()} disabled={q.isFetching}>
                        {t('Refresh')}
                    </Button>
                }
            />

            {!me?.user?.two_factor_enabled && (
                <div className="rise mb-6 flex items-center gap-3 rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm">
                    <ShieldAlert className="size-4 shrink-0 text-warning" />
                    <span className="flex-1">Two-factor authentication is not enabled for the owner account.</span>
                    <Button asChild size="sm" variant="outline">
                        <Link to="/settings">Enable 2FA</Link>
                    </Button>
                </div>
            )}

            <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
                <Stat delay={0} label="Accounts" value={s.accounts_total} sub={`${s.accounts_healthy} healthy`} to="/accounts" />
                <Stat delay={40} label="Account errors" value={s.accounts_error} tone="danger" to="/accounts" />
                <Stat delay={80} label="Active agents" value={s.agents_active} sub={`${s.agents_recent} seen in 7 days`} to="/agents" />
                <Stat delay={120} label="Pending approvals" value={s.approvals_pending} tone="warn" to="/approvals" />
                <Stat delay={160} label="Uncertain sends" value={s.sends_uncertain} tone="warn" to="/approvals?status=uncertain" />
                <Stat delay={200} label="Denied · 24h" value={s.denied_24h} tone="danger" sub={`${s.sent_7d} sent in 7 days`} to="/audit?outcome=denied" />
            </div>

            <div className="mt-8 grid gap-6 lg:grid-cols-5">
                <div className="space-y-6 lg:col-span-3">
                    <Card className="rise gap-0 py-0" style={{ animationDelay: '120ms' }}>
                        <CardContent className="p-5">
                            <SectionTitle aside={<Link to="/approvals" className="text-xs text-primary hover:underline">View all</Link>}>Awaiting your approval</SectionTitle>
                            {d.pending_approvals.length === 0 ? (
                                <p className="py-6 text-center text-sm text-muted-foreground">No send requests are waiting.</p>
                            ) : (
                                <ul>
                                    {d.pending_approvals.map((r) => (
                                        <li key={r.id} className="border-b border-dashed last:border-0">
                                            <Link to={`/approvals/${r.id}`} className="flex items-center gap-3 py-3 text-sm hover:text-primary">
                                                <StatusBadge status="pending" />
                                                <span className="min-w-0 flex-1 truncate">{r.summary}</span>
                                                <span className="hidden text-xs text-muted-foreground sm:inline">{r.agent ?? 'owner'}</span>
                                                <time className="font-mono text-[11px] text-muted-foreground">{relativeTime(r.created_at)}</time>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="rise gap-0 py-0" style={{ animationDelay: '160ms' }}>
                        <CardContent className="p-5">
                            <SectionTitle aside={<Link to="/accounts" className="text-xs text-primary hover:underline">Manage</Link>}>Mailbox health</SectionTitle>
                            {d.accounts.length === 0 ? (
                                <EmptyState
                                    title="No mailboxes yet"
                                    description="Connect your first email account. New accounts are never visible to agents until you grant access."
                                    action={<Button asChild size="sm"><Link to="/accounts?new=1">{t('Add account')}</Link></Button>}
                                />
                            ) : (
                                <ul>
                                    {d.accounts.map((a) => (
                                        <li key={a.id} className="border-b border-dashed last:border-0">
                                            <Link to={`/accounts/${a.id}`} className="flex items-center gap-4 py-3 text-sm hover:text-primary">
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate">{a.name}</p>
                                                    <p className="truncate text-xs text-muted-foreground">{a.email_address}</p>
                                                </div>
                                                <HealthDot health={a.imap_health} label="imap" />
                                                <HealthDot health={a.smtp_health} label="smtp" />
                                                {a.status !== 'active' && <StatusBadge status={a.status} />}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <div className="space-y-6 lg:col-span-2">
                    <Card className="rise gap-0 py-0" style={{ animationDelay: '200ms' }}>
                        <CardContent className="p-5">
                            <SectionTitle aside={d.security_alerts.length > 0 && <Tone tone="danger">{d.security_alerts.length}</Tone>}>Security alerts · 7d</SectionTitle>
                            {d.security_alerts.length === 0 ? (
                                <p className="py-4 text-sm text-muted-foreground">No denied or failed sensitive operations.</p>
                            ) : (
                                <ul>{d.security_alerts.map((e) => <ActivityRow key={e.id} entry={e} />)}</ul>
                            )}
                        </CardContent>
                    </Card>
                    <Card className="rise gap-0 py-0" style={{ animationDelay: '240ms' }}>
                        <CardContent className="p-5">
                            <SectionTitle aside={<Link to="/audit" className="text-xs text-primary hover:underline">Audit log</Link>}>Recent activity</SectionTitle>
                            {d.recent_activity.length === 0 ? (
                                <p className="py-4 text-sm text-muted-foreground">No activity recorded yet.</p>
                            ) : (
                                <ul>{d.recent_activity.map((e) => <ActivityRow key={e.id} entry={e} />)}</ul>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}
