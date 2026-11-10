import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { Tone } from '@/components/common';
import { api } from '@/lib/api';
import { ABILITIES, type Ability, type Permission } from '@/lib/types';
import { cn } from '@/lib/utils';

export interface MatrixAccount {
    id: string;
    name: string;
    email_address: string;
    status: string;
    read_only: boolean;
    sending_disabled: boolean;
}

export const ABILITY_META: Record<Ability, { label: string; help: string; write?: boolean; send?: boolean }> = {
    can_read: { label: 'Read', help: 'List folders and messages, read message content and threads.' },
    can_search: { label: 'Search', help: 'Run IMAP searches.' },
    can_read_attachments: { label: 'Attachments', help: 'List and download attachment content (size-capped).' },
    can_draft: { label: 'Draft', help: 'Create, update, list and delete drafts stored in SAYA Nexus.', write: true },
    can_request_send: { label: 'Request send', help: 'Submit send requests. Every request needs your approval.', write: true, send: true },
    can_execute_approved_send: { label: 'Execute approved', help: 'Trigger delivery of a request you already approved (exact payload only).', write: true, send: true },
    can_mark: { label: 'Mark read/unread', help: 'Change the \\Seen flag.', write: true },
    can_move: { label: 'Move', help: 'Move messages between folders. Permanent deletion is never possible.', write: true },
};

type Grant = Record<Ability, boolean> & { account_id: string; folders: string };

const blank = (accountId: string): Grant => ({ account_id: accountId, folders: '', ...(Object.fromEntries(ABILITIES.map((a) => [a, false])) as Record<Ability, boolean>) });

export function PermissionEditor({ agentId, accounts, permissions, disabled }: { agentId: string; accounts: MatrixAccount[]; permissions: Permission[]; disabled?: boolean }) {
    const qc = useQueryClient();
    const initial = useMemo(() => {
        const map: Record<string, Grant> = {};
        for (const acc of accounts) map[acc.id] = blank(acc.id);
        for (const p of permissions) {
            if (!map[p.account_id]) continue;
            map[p.account_id] = { ...map[p.account_id], ...Object.fromEntries(ABILITIES.map((a) => [a, !!p[a]])), folders: (p.allowed_folders ?? []).join(', ') };
        }
        return map;
    }, [accounts, permissions]);
    const [grants, setGrants] = useState(initial);
    useEffect(() => setGrants(initial), [initial]);

    const dirty = JSON.stringify(grants) !== JSON.stringify(initial);

    const save = useMutation({
        mutationFn: () => {
            const payload = Object.values(grants)
                .filter((g) => ABILITIES.some((a) => g[a]))
                .map((g) => {
                    const folders = g.folders.split(',').map((f) => f.trim()).filter(Boolean);
                    return { account_id: g.account_id, allowed_folders: folders.length ? folders : null, ...Object.fromEntries(ABILITIES.map((a) => [a, g[a]])) };
                });
            return api.put(`agents/${agentId}/permissions`, { grants: payload });
        },
        onSuccess: () => {
            toast.success('Permissions saved');
            qc.invalidateQueries({ queryKey: ['agent', agentId] });
            qc.invalidateQueries({ queryKey: ['permissions'] });
            qc.invalidateQueries({ queryKey: ['agents'] });
            qc.invalidateQueries({ queryKey: ['accounts'] });
        },
        onError: (e) => toast.error(e.message),
    });

    const toggle = (accId: string, ability: Ability, value: boolean) =>
        setGrants((g) => {
            const next = { ...g[accId], [ability]: value };
            // Reading is a prerequisite for search/attachments/draft replies to be meaningful.
            if (value && ability !== 'can_read' && ['can_search', 'can_read_attachments'].includes(ability)) next.can_read = true;
            if (!value && ability === 'can_read') {
                next.can_search = false;
                next.can_read_attachments = false;
            }
            return { ...g, [accId]: next };
        });

    if (accounts.length === 0) return <p className="text-sm text-muted-foreground">No email accounts exist yet.</p>;

    return (
        <div className="space-y-3">
            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full min-w-[900px] text-sm">
                    <thead>
                        <tr className="border-b bg-muted/40 text-[11px] text-muted-foreground">
                            <th className="px-3 py-2 text-start font-normal">Account</th>
                            {ABILITIES.map((a) => (
                                <th key={a} className="px-2 py-2 text-center font-normal">
                                    <Tooltip>
                                        <TooltipTrigger className="cursor-help underline decoration-dotted underline-offset-4">{ABILITY_META[a].label}</TooltipTrigger>
                                        <TooltipContent className="max-w-56">{ABILITY_META[a].help}</TooltipContent>
                                    </Tooltip>
                                </th>
                            ))}
                            <th className="px-3 py-2 text-start font-normal">Folder allowlist</th>
                        </tr>
                    </thead>
                    <tbody>
                        {accounts.map((acc) => {
                            const g = grants[acc.id];
                            const any = ABILITIES.some((a) => g?.[a]);
                            return (
                                <tr key={acc.id} className={cn('border-b last:border-0', any && 'bg-primary/[0.04]')}>
                                    <td className="px-3 py-2.5">
                                        <p className="font-medium">{acc.name}</p>
                                        <p className="text-xs text-muted-foreground" dir="ltr">{acc.email_address}</p>
                                        <div className="mt-1 flex flex-wrap gap-1">
                                            {acc.read_only && <Tone tone="info">read-only</Tone>}
                                            {acc.sending_disabled && <Tone tone="warning">no send</Tone>}
                                            {acc.status !== 'active' && <Tone tone="muted">{acc.status}</Tone>}
                                        </div>
                                    </td>
                                    {ABILITIES.map((a) => {
                                        const blocked = (acc.read_only && ABILITY_META[a].write) || (acc.sending_disabled && ABILITY_META[a].send);
                                        return (
                                            <td key={a} className="px-2 py-2.5 text-center">
                                                <Switch
                                                    checked={!!g?.[a]}
                                                    disabled={disabled}
                                                    onCheckedChange={(v) => toggle(acc.id, a, v)}
                                                    aria-label={`${ABILITY_META[a].label} on ${acc.email_address}`}
                                                    className={cn(blocked && g?.[a] && 'opacity-50')}
                                                />
                                                {blocked && g?.[a] && <p className="mt-1 text-[9px] text-warning">overridden</p>}
                                            </td>
                                        );
                                    })}
                                    <td className="px-3 py-2.5">
                                        <Input
                                            dir="ltr"
                                            value={g?.folders ?? ''}
                                            disabled={disabled || !any}
                                            onChange={(e) => setGrants((s) => ({ ...s, [acc.id]: { ...s[acc.id], folders: e.target.value } }))}
                                            placeholder="all folders"
                                            className="h-8 w-44 text-xs"
                                        />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-xs text-muted-foreground">
                    Unchecked = denied. Account restrictions (read-only / sending disabled) always win over grants. Folder allowlist is comma-separated; empty means all folders.
                </p>
                <div className="flex gap-2">
                    <Button variant="ghost" size="sm" disabled={!dirty || save.isPending} onClick={() => setGrants(initial)}>
                        Reset
                    </Button>
                    <Button size="sm" disabled={!dirty || save.isPending || disabled} onClick={() => save.mutate()}>
                        {save.isPending ? <Loader2 className="size-4 animate-spin" /> : <ShieldCheck className="size-4" />} Save permissions
                    </Button>
                </div>
            </div>
        </div>
    );
}
