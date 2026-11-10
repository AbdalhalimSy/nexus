import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { CheckCheck, Paperclip, Users } from 'lucide-react';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { EmptyState, ErrorState, Loading, PageHeader, Pager, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { Paginated, SendRequestRow } from '@/lib/types';

const FILTERS = ['open', 'pending', 'approved', 'uncertain', 'failed', 'sent', 'rejected', 'expired', 'cancelled', 'all'] as const;

export default function ApprovalsPage() {
    const { t } = useI18n();
    const [params, setParams] = useSearchParams();
    const status = params.get('status') ?? 'open';
    const [page, setPage] = useState(1);
    const q = useQuery({
        queryKey: ['approvals', status, page],
        queryFn: () => api.get<Paginated<SendRequestRow> & { counts: Record<string, number> }>('approvals', { status, page }),
        refetchInterval: 30_000,
    });

    const counts = q.data?.counts ?? {};
    const countFor = (f: string) => {
        if (f === 'all') return Object.values(counts).reduce((a, b) => a + Number(b), 0);
        if (f === 'open') return ['pending', 'approved', 'sending', 'uncertain', 'failed'].reduce((a, s) => a + Number(counts[s] ?? 0), 0);
        return Number(counts[f] ?? 0);
    };

    return (
        <>
            <PageHeader
                eyebrow="Send control"
                title={t('Approvals')}
                description="Agents can never send on their own. Every outbound message is an immutable request that you review and approve — the exact payload, verified by hash."
            />

            <Tabs
                value={status}
                onValueChange={(v) => {
                    setPage(1);
                    setParams(v === 'open' ? {} : { status: v }, { replace: true });
                }}
                className="mb-5"
            >
                <TabsList className="h-auto flex-wrap">
                    {FILTERS.map((f) => (
                        <TabsTrigger key={f} value={f} className="capitalize">
                            {f}
                            <span className="ms-1.5 font-mono text-[10px] text-muted-foreground">{countFor(f)}</span>
                        </TabsTrigger>
                    ))}
                </TabsList>
            </Tabs>

            {q.isLoading ? (
                <Loading />
            ) : q.error ? (
                <ErrorState error={q.error} onRetry={() => q.refetch()} />
            ) : q.data!.data.length === 0 ? (
                <EmptyState icon={<CheckCheck className="size-8" strokeWidth={1.25} />} title="Queue is clear" description="No send requests match this filter." />
            ) : (
                <>
                    <ul className="rise space-y-2">
                        {q.data!.data.map((r) => (
                            <li key={r.request_id}>
                                <Link
                                    to={`/approvals/${r.request_id}`}
                                    className="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border bg-card px-4 py-3 transition-colors hover:border-primary/40"
                                >
                                    <StatusBadge status={r.status} />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm">{r.summary}</p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {r.source === 'agent' ? `by ${r.agent?.name ?? 'deleted agent'}` : 'by owner'} · from {r.account?.email ?? '—'}
                                        </p>
                                    </div>
                                    <span className="inline-flex items-center gap-1 font-mono text-xs text-muted-foreground">
                                        <Users className="size-3" /> {r.recipients_count}
                                    </span>
                                    {r.attachments_count > 0 && (
                                        <span className="inline-flex items-center gap-1 font-mono text-xs text-muted-foreground">
                                            <Paperclip className="size-3" /> {r.attachments_count}
                                        </span>
                                    )}
                                    {r.status === 'pending' && r.expires_at && <Tone tone="muted">expires {relativeTime(r.expires_at)}</Tone>}
                                    <time className="font-mono text-[11px] text-muted-foreground">{relativeTime(r.created_at)}</time>
                                </Link>
                            </li>
                        ))}
                    </ul>
                    <Pager page={q.data!.meta.page} lastPage={q.data!.meta.last_page} onPage={setPage} />
                </>
            )}
        </>
    );
}
