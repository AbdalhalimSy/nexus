import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { Card, CardContent } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { EmptyState, ErrorState, Loading, PageHeader, SectionTitle, StatusBadge } from '@/components/common';
import { ABILITY_META, PermissionEditor, type MatrixAccount } from '@/components/PermissionEditor';
import { api } from '@/lib/api';
import { useI18n } from '@/lib/i18n';
import { ABILITIES, type Agent, type Permission } from '@/lib/types';
import { cn } from '@/lib/utils';

interface MatrixResponse {
    abilities: string[];
    accounts: MatrixAccount[];
    agents: (Agent & { permissions: Permission[] })[];
}

export default function PermissionsPage() {
    const { t } = useI18n();
    const [params, setParams] = useSearchParams();
    const q = useQuery({ queryKey: ['permissions'], queryFn: () => api.get<MatrixResponse>('permissions') });
    const [agentId, setAgentId] = useState<string | null>(params.get('agent'));

    useEffect(() => {
        if (!agentId && q.data?.agents.length) setAgentId(q.data.agents[0].id);
    }, [q.data, agentId]);

    if (q.isLoading) return <Loading />;
    if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
    const d = q.data!;
    const agent = d.agents.find((a) => a.id === agentId);

    const select = (id: string) => {
        setAgentId(id);
        params.set('agent', id);
        setParams(params, { replace: true });
    };

    return (
        <>
            <PageHeader
                eyebrow="Access control"
                title={t('Permissions')}
                description="Default deny. An agent can only touch an account it is explicitly granted, and only with the abilities checked below. Account IDs are opaque UUIDs — guessing or changing one never grants access."
            />

            {d.agents.length === 0 || d.accounts.length === 0 ? (
                <EmptyState
                    title="Nothing to grant yet"
                    description={d.agents.length === 0 ? <>Create an agent first on the <Link className="text-primary underline" to="/agents">Agents</Link> page.</> : <>Add an email account first.</>}
                />
            ) : (
                <div className="space-y-6">
                    <Card className="rise gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Matrix · click a row to edit</SectionTitle>
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[640px] text-sm">
                                    <thead>
                                        <tr className="text-[11px] text-muted-foreground">
                                            <th className="py-2 pe-3 text-start font-normal">Agent</th>
                                            {d.accounts.map((acc) => (
                                                <th key={acc.id} className="px-2 py-2 text-center font-normal">
                                                    <span className="block max-w-36 truncate" title={acc.email_address}>{acc.name}</span>
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {d.agents.map((ag) => (
                                            <tr
                                                key={ag.id}
                                                onClick={() => select(ag.id)}
                                                className={cn('cursor-pointer border-t transition-colors hover:bg-accent/40', ag.id === agentId && 'bg-accent/60')}
                                            >
                                                <td className="py-2.5 pe-3">
                                                    <span className="me-2">{ag.name}</span>
                                                    {ag.status !== 'active' && <StatusBadge status={ag.status} />}
                                                </td>
                                                {d.accounts.map((acc) => {
                                                    const p = ag.permissions.find((x) => x.account_id === acc.id);
                                                    const granted = p ? ABILITIES.filter((ab) => p[ab]) : [];
                                                    return (
                                                        <td key={acc.id} className="px-2 py-2.5 text-center">
                                                            {granted.length === 0 ? (
                                                                <span className="font-mono text-xs text-muted-foreground/50">—</span>
                                                            ) : (
                                                                <Tooltip>
                                                                    <TooltipTrigger asChild>
                                                                        <span className="inline-flex gap-0.5">
                                                                            {ABILITIES.map((ab) => (
                                                                                <span key={ab} className={cn('h-3 w-1.5 rounded-sm', p?.[ab] ? (ABILITY_META[ab].send ? 'bg-warning' : 'bg-primary') : 'bg-border')} />
                                                                            ))}
                                                                        </span>
                                                                    </TooltipTrigger>
                                                                    <TooltipContent>
                                                                        {granted.map((g) => ABILITY_META[g].label).join(' · ')}
                                                                        {p?.allowed_folders?.length ? ` · folders: ${p.allowed_folders.join(', ')}` : ''}
                                                                    </TooltipContent>
                                                                </Tooltip>
                                                            )}
                                                        </td>
                                                    );
                                                })}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <p className="mt-3 text-[11px] text-muted-foreground">
                                Bars = the eight abilities in order (read, search, attachments, draft, request send, execute approved, mark, move). Amber bars are send-related.
                            </p>
                        </CardContent>
                    </Card>

                    {agent && (
                        <Card className="rise gap-0 py-0">
                            <CardContent className="p-5">
                                <SectionTitle
                                    aside={
                                        <Select value={agent.id} onValueChange={select}>
                                            <SelectTrigger size="sm" className="h-8 w-56 text-xs"><SelectValue /></SelectTrigger>
                                            <SelectContent>{d.agents.map((a) => <SelectItem key={a.id} value={a.id}>{a.name}</SelectItem>)}</SelectContent>
                                        </Select>
                                    }
                                >
                                    Editing · {agent.name}
                                </SectionTitle>
                                <PermissionEditor agentId={agent.id} accounts={d.accounts} permissions={agent.permissions} />
                            </CardContent>
                        </Card>
                    )}
                </div>
            )}
        </>
    );
}
