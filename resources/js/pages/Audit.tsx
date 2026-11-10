import { useState, type FormEvent } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { ChevronDown, Search } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { EmptyState, ErrorState, Loading, PageHeader, Pager, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { AuditEntry, Paginated } from '@/lib/types';
import { cn } from '@/lib/utils';

const CATEGORIES = ['auth', 'account', 'agent', 'access', 'mail', 'send', 'security', 'system'];

function FilterSelect({ value, onChange, placeholder, options }: { value: string; onChange: (v: string) => void; placeholder: string; options: string[] }) {
    return (
        <Select value={value || 'any'} onValueChange={(v) => onChange(v === 'any' ? '' : v)}>
            <SelectTrigger className="w-36 capitalize"><SelectValue placeholder={placeholder} /></SelectTrigger>
            <SelectContent>
                <SelectItem value="any">Any {placeholder.toLowerCase()}</SelectItem>
                {options.map((o) => <SelectItem key={o} value={o} className="capitalize">{o}</SelectItem>)}
            </SelectContent>
        </Select>
    );
}

function Row({ e }: { e: AuditEntry }) {
    const [open, setOpen] = useState(false);
    const hasContext = e.context && Object.keys(e.context).length > 0;
    return (
        <>
            <tr className={cn('border-b text-sm', hasContext && 'cursor-pointer hover:bg-accent/30')} onClick={() => hasContext && setOpen(!open)}>
                <td className="py-2.5 ps-4 pe-3 font-mono text-[11px] whitespace-nowrap text-muted-foreground">{formatDate(e.created_at, { dateStyle: 'short', timeStyle: 'medium' })}</td>
                <td className="px-3 py-2.5">
                    <span className="capitalize">{e.actor_type}</span>
                    {e.agent && <span className="block text-xs text-muted-foreground">{e.agent.name}</span>}
                </td>
                <td className="px-3 py-2.5"><Tone tone="muted">{e.category}</Tone></td>
                <td className="px-3 py-2.5 font-mono text-xs">{e.action}</td>
                <td className="px-3 py-2.5 text-xs text-muted-foreground" dir="ltr">{e.account ?? '—'}</td>
                <td className="px-3 py-2.5">
                    <StatusBadge status={e.outcome} />
                    {e.severity !== 'info' && <Tone tone={e.severity === 'critical' ? 'danger' : 'warning'} className="ms-1">{e.severity}</Tone>}
                </td>
                <td className="px-3 py-2.5 font-mono text-[11px] text-muted-foreground">{e.ip_address ?? '—'}</td>
                <td className="pe-4 text-end">{hasContext && <ChevronDown className={cn('inline size-3.5 text-muted-foreground transition-transform', open && 'rotate-180')} />}</td>
            </tr>
            {open && hasContext && (
                <tr className="border-b bg-muted/30">
                    <td colSpan={8} className="px-4 py-3">
                        <pre dir="ltr" className="overflow-x-auto font-mono text-[11px] leading-relaxed">{JSON.stringify(e.context, null, 2)}</pre>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function AuditPage() {
    const { t } = useI18n();
    const [params, setParams] = useSearchParams();
    const [search, setSearch] = useState(params.get('q') ?? '');
    const filters = {
        category: params.get('category') ?? '',
        outcome: params.get('outcome') ?? '',
        actor_type: params.get('actor_type') ?? '',
        agent: params.get('agent') ?? '',
        account: params.get('account') ?? '',
        q: params.get('q') ?? '',
        page: Number(params.get('page') ?? 1),
    };

    const q = useQuery({ queryKey: ['audit', filters], queryFn: () => api.get<Paginated<AuditEntry>>('audit-logs', filters) });

    const setFilter = (key: string, value: string) => {
        const next = new URLSearchParams(params);
        if (value) next.set(key, value);
        else next.delete(key);
        if (key !== 'page') next.delete('page');
        setParams(next, { replace: true });
    };
    const submit = (e: FormEvent) => {
        e.preventDefault();
        setFilter('q', search.trim());
    };
    const anyFilter = ['category', 'outcome', 'actor_type', 'agent', 'account', 'q'].some((k) => params.get(k));

    return (
        <>
            <PageHeader
                eyebrow="Accountability"
                title={t('Audit logs')}
                description="Every owner action, agent tool call, permission denial and send transition. Secrets and message bodies are redacted before they are written."
            />

            <div className="rise mb-4 flex flex-wrap items-center gap-2">
                <FilterSelect value={filters.category} onChange={(v) => setFilter('category', v)} placeholder="Category" options={CATEGORIES} />
                <FilterSelect value={filters.outcome} onChange={(v) => setFilter('outcome', v)} placeholder="Outcome" options={['success', 'denied', 'failed']} />
                <FilterSelect value={filters.actor_type} onChange={(v) => setFilter('actor_type', v)} placeholder="Actor" options={['owner', 'agent', 'system']} />
                <form onSubmit={submit} className="relative">
                    <Search className="pointer-events-none absolute start-2.5 top-1/2 size-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Action contains…" className="w-52 ps-8" maxLength={80} />
                </form>
                {anyFilter && (
                    <Button variant="ghost" size="sm" onClick={() => { setSearch(''); setParams({}, { replace: true }); }}>
                        Clear filters
                    </Button>
                )}
                {(filters.agent || filters.account) && <Tone tone="info">{filters.agent ? 'filtered by agent' : 'filtered by account'}</Tone>}
            </div>

            {q.isLoading ? (
                <Loading />
            ) : q.error ? (
                <ErrorState error={q.error} onRetry={() => q.refetch()} />
            ) : q.data!.data.length === 0 ? (
                <EmptyState title="No entries" description="Nothing matches these filters." />
            ) : (
                <>
                    <div className="rise overflow-x-auto rounded-lg border bg-card">
                        <table className="w-full min-w-[960px]">
                            <thead>
                                <tr className="border-b bg-muted/40 text-start text-[11px] text-muted-foreground">
                                    <th className="py-2 ps-4 pe-3 text-start font-normal">Time</th>
                                    <th className="px-3 py-2 text-start font-normal">Actor</th>
                                    <th className="px-3 py-2 text-start font-normal">Category</th>
                                    <th className="px-3 py-2 text-start font-normal">Action</th>
                                    <th className="px-3 py-2 text-start font-normal">Account</th>
                                    <th className="px-3 py-2 text-start font-normal">Outcome</th>
                                    <th className="px-3 py-2 text-start font-normal">IP</th>
                                    <th />
                                </tr>
                            </thead>
                            <tbody>{q.data!.data.map((e) => <Row key={e.id} e={e} />)}</tbody>
                        </table>
                    </div>
                    <div className="flex items-center justify-between">
                        <span className="pt-4 font-mono text-[11px] text-muted-foreground">{q.data!.meta.total} entries</span>
                        <Pager page={q.data!.meta.page} lastPage={q.data!.meta.last_page} onPage={(p) => setFilter('page', String(p))} />
                    </div>
                </>
            )}
        </>
    );
}
