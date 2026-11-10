import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Archive, FileText, Folder as FolderIcon, Inbox, Layers, Paperclip, PenSquare, RefreshCw, Search, Send, Star, Trash, TriangleAlert } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { ConfirmDialog, EmptyState, ErrorState, Loading, PageHeader, Pager, Tone } from '@/components/common';
import { ComposeDialog, type ComposeInit } from '@/components/explorer/ComposeDialog';
import { MessageReader, type Selection } from '@/components/explorer/MessageReader';
import { api } from '@/lib/api';
import { addrList, addrShort, relativeTime, shortDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { Account, Draft, Folder, MessageSummary, Paginated } from '@/lib/types';
import { cn } from '@/lib/utils';

const UNIFIED = '__unified__';

const folderIcon = (f: Folder) => {
    switch (f.special_use) {
        case 'inbox':
            return Inbox;
        case 'sent':
            return Send;
        case 'drafts':
            return FileText;
        case 'trash':
            return Trash;
        case 'archive':
        case 'all':
            return Archive;
        case 'flagged':
            return Star;
        case 'junk':
            return TriangleAlert;
        default:
            return FolderIcon;
    }
};

interface ListResponse {
    folder: string;
    page: number;
    per_page: number;
    total: number;
    messages: MessageSummary[];
}

function MessageRow({ m, active, onClick, showAccount }: { m: MessageSummary; active: boolean; onClick: () => void; showAccount?: boolean }) {
    return (
        <li>
            <button
                type="button"
                onClick={onClick}
                className={cn(
                    'relative flex w-full flex-col gap-0.5 border-b px-4 py-3 text-start transition-colors',
                    active ? 'bg-accent' : 'hover:bg-accent/40',
                )}
            >
                {!m.seen && <span className="absolute start-1.5 top-[1.15rem] size-1.5 rounded-full bg-primary" />}
                <div className="flex items-baseline gap-2">
                    <span className={cn('min-w-0 flex-1 truncate text-sm', !m.seen && 'font-semibold')}>{addrShort(m.from)}</span>
                    <time className="shrink-0 font-mono text-[10px] text-muted-foreground">{shortDate(m.date)}</time>
                </div>
                <div className="flex items-center gap-1.5">
                    <span className={cn('min-w-0 flex-1 truncate text-[13px]', m.seen ? 'text-muted-foreground' : 'text-foreground')}>{m.subject || '(no subject)'}</span>
                    {m.flagged && <Star className="size-3 shrink-0 fill-primary text-primary" />}
                    {m.has_attachments && <Paperclip className="size-3 shrink-0 text-muted-foreground" />}
                </div>
                {showAccount && <span className="truncate font-mono text-[10px] text-muted-foreground/80">{m.account_email}</span>}
            </button>
        </li>
    );
}

function DraftsPanel({ accounts, onOpen }: { accounts: Account[]; onOpen: (d: Draft) => void }) {
    const qc = useQueryClient();
    const [page, setPage] = useState(1);
    const [account, setAccount] = useState('all');
    const [toDelete, setToDelete] = useState<Draft | null>(null);
    const q = useQuery({
        queryKey: ['drafts', account, page],
        queryFn: () => api.get<Paginated<Draft>>('drafts', { page, account: account === 'all' ? undefined : account }),
    });
    const del = useMutation({
        mutationFn: (id: string) => api.del(`drafts/${id}`),
        onSuccess: () => {
            toast.success('Draft deleted');
            setToDelete(null);
            qc.invalidateQueries({ queryKey: ['drafts'] });
        },
        onError: (e) => toast.error(e.message),
    });

    return (
        <div className="rise">
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Select value={account} onValueChange={(v) => { setAccount(v); setPage(1); }}>
                    <SelectTrigger className="w-72"><SelectValue /></SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">All accounts</SelectItem>
                        {accounts.map((a) => <SelectItem key={a.id} value={a.id}>{a.email_address}</SelectItem>)}
                    </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">Drafts live in SAYA Nexus (not on the mail server) so agents and you can iterate safely before sending.</p>
            </div>
            {q.isLoading ? (
                <Loading />
            ) : q.error ? (
                <ErrorState error={q.error} />
            ) : q.data!.data.length === 0 ? (
                <EmptyState title="No drafts" description="Drafts created by you or by agents with draft permission appear here." />
            ) : (
                <>
                    <ul className="divide-y overflow-hidden rounded-lg border bg-card">
                        {q.data!.data.map((d) => (
                            <li key={d.draft_id} className="flex flex-wrap items-center gap-3 px-4 py-3 text-sm">
                                <button type="button" className="min-w-0 flex-1 text-start" onClick={() => onOpen(d)}>
                                    <p className="truncate font-medium hover:text-primary">{d.subject || '(no subject)'}</p>
                                    <p className="truncate text-xs text-muted-foreground" dir="ltr">
                                        {d.account_email} → {addrList(d.to) || '(no recipients)'}
                                    </p>
                                </button>
                                {d.reference && <Tone tone="muted">{d.reference.mode.replace('_', ' ')}</Tone>}
                                <Tone tone={d.created_by === 'agent' ? 'info' : 'muted'}>{d.created_by === 'agent' ? d.agent_name ?? 'agent' : 'owner'}</Tone>
                                <time className="font-mono text-[11px] text-muted-foreground">{relativeTime(d.updated_at)}</time>
                                <Button size="sm" variant="ghost" className="text-destructive" onClick={() => setToDelete(d)}>
                                    Delete
                                </Button>
                            </li>
                        ))}
                    </ul>
                    <Pager page={q.data!.meta.page} lastPage={q.data!.meta.last_page} onPage={setPage} />
                </>
            )}
            <ConfirmDialog
                open={!!toDelete}
                onOpenChange={(o) => !o && setToDelete(null)}
                title="Delete this draft?"
                description="The draft is removed from SAYA Nexus. Nothing on the mail server is affected."
                confirmLabel="Delete"
                destructive
                pending={del.isPending}
                onConfirm={() => toDelete && del.mutate(toDelete.draft_id)}
            />
        </div>
    );
}

export default function ExplorerPage() {
    const { t } = useI18n();
    const qc = useQueryClient();
    const [tab, setTab] = useState<'mail' | 'drafts'>('mail');
    const [accountId, setAccountId] = useState<string>(UNIFIED);
    const [folder, setFolder] = useState('INBOX');
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [unseen, setUnseen] = useState(false);
    const [selection, setSelection] = useState<Selection | null>(null);
    const [compose, setCompose] = useState<ComposeInit | null>(null);

    const accountsQ = useQuery({ queryKey: ['accounts'], queryFn: () => api.get<{ data: Account[] }>('accounts') });
    const usable = useMemo(() => (accountsQ.data?.data ?? []).filter((a) => a.status === 'active' && a.has_credentials), [accountsQ.data]);
    const unified = accountId === UNIFIED;
    const folderAccount = unified ? selection?.accountId : accountId;

    useEffect(() => {
        if (!unified && accountsQ.data && !usable.some((a) => a.id === accountId)) setAccountId(UNIFIED);
    }, [accountsQ.data, usable, accountId, unified]);

    const foldersQ = useQuery({
        queryKey: ['folders', folderAccount],
        enabled: !!folderAccount,
        queryFn: () => api.get<{ data: Folder[] }>(`mail/${folderAccount}/folders`),
        staleTime: 300_000,
    });

    const listQ = useQuery({
        queryKey: ['messages', accountId, folder, page, query, unseen],
        enabled: !unified,
        queryFn: () => api.get<ListResponse>(`mail/${accountId}/messages`, { folder, page, per_page: 25, query, unseen }),
        staleTime: 30_000,
    });
    const unifiedQ = useQuery({
        queryKey: ['unified', query, unseen],
        enabled: unified && usable.length > 0,
        queryFn: () => api.get<{ messages: MessageSummary[]; errors: { account_email: string; error: string }[]; per_account: number }>('mail/unified', { query, unseen }),
        staleTime: 30_000,
    });

    const active = unified ? unifiedQ : listQ;
    const messages = unified ? unifiedQ.data?.messages ?? [] : listQ.data?.messages ?? [];
    const lastPage = listQ.data ? Math.max(1, Math.ceil(listQ.data.total / listQ.data.per_page)) : 1;

    const submitSearch = (e: FormEvent) => {
        e.preventDefault();
        setPage(1);
        setQuery(search.trim());
    };

    const chooseAccount = (id: string) => {
        setAccountId(id);
        setFolder('INBOX');
        setPage(1);
        setSelection(null);
    };

    if (accountsQ.isLoading) return <Loading />;

    return (
        <>
            <PageHeader
                eyebrow="Mail"
                title={t('Email explorer')}
                description="Browse, search and act on mail across every connected account. Everything is fetched live and on demand."
                actions={
                    <>
                        <Tabs value={tab} onValueChange={(v) => setTab(v as 'mail' | 'drafts')}>
                            <TabsList>
                                <TabsTrigger value="mail">Mail</TabsTrigger>
                                <TabsTrigger value="drafts">{t('Drafts')}</TabsTrigger>
                            </TabsList>
                        </Tabs>
                        <Button onClick={() => setCompose({ mode: 'new', accountId: unified ? undefined : accountId })} disabled={usable.length === 0}>
                            <PenSquare className="size-4" /> {t('Compose')}
                        </Button>
                    </>
                }
            />

            <ComposeDialog init={compose} accounts={accountsQ.data?.data ?? []} onClose={() => setCompose(null)} />

            {usable.length === 0 ? (
                <EmptyState
                    title="No usable mailboxes"
                    description="Add an account with valid credentials and make sure it is active."
                    action={<Button asChild><Link to="/accounts?new=1">{t('Add account')}</Link></Button>}
                />
            ) : tab === 'drafts' ? (
                <DraftsPanel accounts={accountsQ.data?.data ?? []} onOpen={(d) => setCompose({ mode: (d.reference?.mode as ComposeInit['mode']) ?? 'new', draft: d })} />
            ) : (
                <div className="rise grid min-h-[70vh] overflow-hidden rounded-lg border bg-card lg:grid-cols-[13rem_22rem_1fr]">
                    {/* Accounts + folders */}
                    <aside className="border-b bg-sidebar/60 p-3 lg:border-e lg:border-b-0">
                        <p className="px-2 pb-2 font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">Accounts</p>
                        <nav className="space-y-0.5">
                            <button
                                type="button"
                                onClick={() => chooseAccount(UNIFIED)}
                                className={cn('flex w-full items-center gap-2 rounded px-2 py-1.5 text-start text-sm', unified ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent/50')}
                            >
                                <Layers className="size-3.5" /> Unified inbox
                            </button>
                            {usable.map((a) => (
                                <button
                                    key={a.id}
                                    type="button"
                                    onClick={() => chooseAccount(a.id)}
                                    className={cn('block w-full truncate rounded px-2 py-1.5 text-start text-sm', accountId === a.id ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent/50')}
                                    title={a.email_address}
                                >
                                    {a.name}
                                </button>
                            ))}
                        </nav>
                        {!unified && (
                            <>
                                <p className="px-2 pt-5 pb-2 font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">Folders</p>
                                {foldersQ.isLoading ? (
                                    <p className="px-2 text-xs text-muted-foreground">Loading…</p>
                                ) : foldersQ.error ? (
                                    <p className="px-2 text-xs text-destructive">{(foldersQ.error as Error).message}</p>
                                ) : (
                                    <nav className="max-h-[46vh] space-y-0.5 overflow-y-auto">
                                        {(foldersQ.data?.data ?? [])
                                            .filter((f) => f.selectable)
                                            .map((f) => {
                                                const Icon = folderIcon(f);
                                                return (
                                                    <button
                                                        key={f.path}
                                                        type="button"
                                                        title={f.path}
                                                        onClick={() => {
                                                            setFolder(f.path);
                                                            setPage(1);
                                                            setSelection(null);
                                                        }}
                                                        className={cn(
                                                            'flex w-full items-center gap-2 truncate rounded px-2 py-1.5 text-start text-sm',
                                                            folder === f.path ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent/50',
                                                        )}
                                                    >
                                                        <Icon className="size-3.5 shrink-0" /> <span className="truncate">{f.name}</span>
                                                    </button>
                                                );
                                            })}
                                    </nav>
                                )}
                            </>
                        )}
                    </aside>

                    {/* Message list */}
                    <section className="flex min-h-0 flex-col border-b lg:border-e lg:border-b-0">
                        <form onSubmit={submitSearch} className="space-y-2 border-b p-3">
                            <div className="relative">
                                <Search className="pointer-events-none absolute start-2.5 top-1/2 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={unified ? 'Search all inboxes' : `Search ${folder}`} className="h-8 ps-8 text-sm" maxLength={200} />
                            </div>
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <label className="flex items-center gap-2">
                                    <Switch checked={unseen} onCheckedChange={(v) => { setUnseen(v); setPage(1); }} className="scale-90" /> Unread only
                                </label>
                                <Button type="button" variant="ghost" size="icon" className="size-7" onClick={() => active.refetch()} disabled={active.isFetching} aria-label="Refresh">
                                    <RefreshCw className={cn('size-3.5', active.isFetching && 'animate-spin')} />
                                </Button>
                            </div>
                            {query && (
                                <p className="text-[11px] text-muted-foreground">
                                    Results for “{query}” ·{' '}
                                    <button type="button" className="underline" onClick={() => { setQuery(''); setSearch(''); }}>
                                        clear
                                    </button>
                                </p>
                            )}
                        </form>
                        <div className="min-h-0 flex-1 overflow-y-auto lg:max-h-[64vh]">
                            {active.isLoading ? (
                                <div className="px-4"><Loading label="Contacting mail server…" /></div>
                            ) : active.error ? (
                                <div className="p-3"><ErrorState error={active.error} onRetry={() => active.refetch()} /></div>
                            ) : messages.length === 0 ? (
                                <p className="p-6 text-center text-sm text-muted-foreground">No messages.</p>
                            ) : (
                                <ul>
                                    {messages.map((m) => {
                                        const acc = m.account_id ?? accountId;
                                        return (
                                            <MessageRow
                                                key={`${acc}:${m.folder}:${m.uid}`}
                                                m={m}
                                                showAccount={unified}
                                                active={selection?.accountId === acc && selection.folder === m.folder && selection.uid === m.uid}
                                                onClick={() => {
                                                    setSelection({ accountId: acc, folder: m.folder, uid: m.uid });
                                                    if (!m.seen) {
                                                        setTimeout(() => {
                                                            qc.invalidateQueries({ queryKey: unified ? ['unified'] : ['messages'] });
                                                        }, 1200);
                                                    }
                                                }}
                                            />
                                        );
                                    })}
                                </ul>
                            )}
                            {unified && (unifiedQ.data?.errors ?? []).map((e) => (
                                <p key={e.account_email} className="border-t px-4 py-2 text-[11px] text-destructive">
                                    {e.account_email}: {e.error}
                                </p>
                            ))}
                        </div>
                        {!unified && listQ.data && (
                            <div className="flex items-center justify-between border-t px-3 py-2 text-[11px] text-muted-foreground">
                                <span className="font-mono">{listQ.data.total} messages</span>
                                <Pager page={page} lastPage={lastPage} onPage={(p) => { setPage(p); setSelection(null); }} />
                            </div>
                        )}
                        {unified && unifiedQ.data && (
                            <p className="border-t px-3 py-2 text-[11px] text-muted-foreground">Latest {unifiedQ.data.per_account} per account. Pick an account for full paging.</p>
                        )}
                    </section>

                    {/* Reader */}
                    <section className="min-h-0 p-5">
                        <MessageReader
                            selection={selection}
                            folders={foldersQ.data?.data ?? []}
                            onCompose={setCompose}
                            onMoved={() => setSelection(null)}
                        />
                    </section>
                </div>
            )}
        </>
    );
}
