import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Download, FolderInput, Forward, ImageOff, Loader2, Mail, MailOpen, Paperclip, Reply, ReplyAll } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { EmptyState, ErrorState, Loading, Tone } from '@/components/common';
import { api, buildQuery } from '@/lib/api';
import { addr, addrList, addrShort, bytes, formatDate, shortDate } from '@/lib/format';
import type { EmailThread, Folder, MessageDetail, MessageSummary } from '@/lib/types';
import type { ComposeInit } from './ComposeDialog';

export interface Selection {
    accountId: string;
    folder: string;
    uid: number;
}

/** Makes already-sanitized HTML open links in a new tab; it is rendered in a sandbox without scripts or same-origin access. */
function prepareHtml(html: string, remoteImages: boolean): string {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    doc.querySelectorAll('a[href]').forEach((a) => {
        a.setAttribute('target', '_blank');
        a.setAttribute('rel', 'noopener noreferrer nofollow');
    });
    const style =
        '<style>html{color-scheme:light}body{margin:20px;font:14px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;color:#1f1d1a;background:#fff;word-wrap:break-word;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%}blockquote{margin:0 0 0 8px;padding-left:10px;border-left:2px solid #ddd;color:#555}a{color:#8a5a12}</style>';
    return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:${remoteImages ? ' https:' : ''}; style-src 'unsafe-inline'">${style}</head><body>${doc.body.innerHTML}</body></html>`;
}

function threadMessages(payload: EmailThread | undefined): MessageSummary[] {
    return Array.isArray(payload?.messages) ? payload.messages : [];
}

function ThreadList({ messages, note, currentUid }: { messages: MessageSummary[]; note?: string; currentUid: number }) {
    return (
        <div className="space-y-2">
            {note && <p className="text-[11px] text-muted-foreground">{note}</p>}
            <ul className="divide-y rounded-md border">
                {messages.map((t) => (
                    <li key={`${t.folder}:${t.uid}`} className={`flex items-center gap-3 px-3 py-2.5 text-sm ${t.uid === currentUid ? 'bg-accent/50' : ''}`}>
                        <span className={`signal-dot shrink-0 ${t.seen ? 'bg-transparent text-transparent' : 'bg-primary text-primary'}`} />
                        <span className="w-40 shrink-0 truncate">{addrShort(t.from)}</span>
                        <span className="min-w-0 flex-1 truncate text-muted-foreground">{t.subject}</span>
                        <time className="font-mono text-[11px] text-muted-foreground">{shortDate(t.date)}</time>
                    </li>
                ))}
                {messages.length <= 1 && <li className="px-3 py-4 text-center text-xs text-muted-foreground">No other messages from this conversation were found in this folder.</li>}
            </ul>
        </div>
    );
}

export function MessageReader({
    selection,
    folders,
    onCompose,
    onMoved,
}: {
    selection: Selection | null;
    folders: Folder[];
    onCompose: (init: ComposeInit) => void;
    onMoved: () => void;
}) {
    const qc = useQueryClient();
    const [remoteImages, setRemoteImages] = useState(false);
    const key = selection ? ['message', selection.accountId, selection.folder, selection.uid, remoteImages] : ['message', 'none'];

    const q = useQuery({
        queryKey: key,
        enabled: !!selection,
        queryFn: () => api.get<{ data: MessageDetail }>(`mail/${selection!.accountId}/message`, { folder: selection!.folder, uid: selection!.uid, remote_images: remoteImages, mark_seen: true }),
        staleTime: 60_000,
    });
    const thread = useQuery({
        queryKey: ['thread', selection?.accountId, selection?.folder, selection?.uid],
        enabled: false,
        queryFn: () => api.get<{ data: EmailThread }>(`mail/${selection!.accountId}/thread`, { folder: selection!.folder, uid: selection!.uid }),
    });

    const invalidateLists = () => {
        qc.invalidateQueries({ queryKey: ['messages'] });
        qc.invalidateQueries({ queryKey: ['unified'] });
    };

    const flag = useMutation({
        mutationFn: (seen: boolean) => api.post(`mail/${selection!.accountId}/flags`, { folder: selection!.folder, uid: selection!.uid, seen }),
        onSuccess: (_d, seen) => {
            toast.success(seen ? 'Marked as read' : 'Marked as unread');
            invalidateLists();
        },
        onError: (e) => toast.error(e.message),
    });

    const move = useMutation({
        mutationFn: (destination: string) => api.post(`mail/${selection!.accountId}/move`, { folder: selection!.folder, uid: selection!.uid, destination }),
        onSuccess: (_d, destination) => {
            toast.success(`Moved to ${destination}`);
            invalidateLists();
            onMoved();
        },
        onError: (e) => toast.error(e.message),
    });

    const srcDoc = useMemo(() => (q.data?.data.html ? prepareHtml(q.data.data.html, q.data.data.remote_images_loaded) : null), [q.data]);

    if (!selection) return <EmptyState title="Select a message" description="Message content is fetched on demand from the mail server and never stored by SAYA Nexus." icon={<Mail className="size-8" strokeWidth={1.25} />} />;
    if (q.isLoading) return <Loading label="Fetching message…" />;
    if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
    const m = q.data!.data;

    const reply = (mode: 'reply' | 'reply_all' | 'forward') =>
        onCompose({
            mode,
            accountId: selection.accountId,
            folder: selection.folder,
            uid: selection.uid,
            to: mode === 'forward' ? '' : (m.reply_to ?? m.from)?.email ?? '',
            subject: mode === 'forward' ? (/^fwd?:/i.test(m.subject) ? m.subject : `Fwd: ${m.subject}`) : /^re:/i.test(m.subject) ? m.subject : `Re: ${m.subject}`,
        });

    const attachmentUrl = (index: number) => `/api/mail/${selection.accountId}/attachment${buildQuery({ folder: selection.folder, uid: selection.uid, index })}`;
    const moveTargets = folders.filter((f) => f.selectable && f.path !== selection.folder);

    return (
        <article className="flex h-full min-h-0 flex-col">
            <header className="border-b pb-4">
                <h2 className="font-display text-2xl leading-tight break-words md:text-3xl">{m.subject || '(no subject)'}</h2>
                <div className="mt-3 flex flex-wrap items-start justify-between gap-3 text-sm">
                    <div className="min-w-0 space-y-0.5">
                        <p className="truncate">
                            <span className="font-medium">{addrShort(m.from)}</span> <span className="text-xs text-muted-foreground" dir="ltr">&lt;{m.from?.email}&gt;</span>
                        </p>
                        <p className="truncate text-xs text-muted-foreground" dir="ltr">to {addrList(m.to) || '—'}</p>
                        {m.cc.length > 0 && <p className="truncate text-xs text-muted-foreground" dir="ltr">cc {addrList(m.cc)}</p>}
                        {m.reply_to && <p className="truncate text-xs text-muted-foreground" dir="ltr">reply-to {addr(m.reply_to)}</p>}
                    </div>
                    <time className="font-mono text-xs text-muted-foreground">{formatDate(m.date)}</time>
                </div>
                <div className="mt-4 flex flex-wrap items-center gap-1.5">
                    <Button size="sm" variant="outline" onClick={() => reply('reply')}>
                        <Reply className="size-3.5 rtl:-scale-x-100" /> Reply
                    </Button>
                    <Button size="sm" variant="outline" onClick={() => reply('reply_all')}>
                        <ReplyAll className="size-3.5 rtl:-scale-x-100" /> Reply all
                    </Button>
                    <Button size="sm" variant="outline" onClick={() => reply('forward')}>
                        <Forward className="size-3.5 rtl:-scale-x-100" /> Forward
                    </Button>
                    <span className="mx-1 h-5 w-px bg-border" />
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <Button size="icon" variant="ghost" className="size-8" onClick={() => flag.mutate(false)} disabled={flag.isPending} aria-label="Mark unread">
                                <MailOpen className="size-4" />
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>Mark unread</TooltipContent>
                    </Tooltip>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button size="sm" variant="ghost" disabled={move.isPending || moveTargets.length === 0}>
                                {move.isPending ? <Loader2 className="size-3.5 animate-spin" /> : <FolderInput className="size-3.5" />} Move
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="max-h-72 overflow-y-auto">
                            <DropdownMenuLabel className="text-xs text-muted-foreground">Move to folder (never deletes)</DropdownMenuLabel>
                            {moveTargets.map((f) => (
                                <DropdownMenuItem key={f.path} onClick={() => move.mutate(f.path)}>
                                    {f.path}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </header>

            <Tabs defaultValue="message" className="mt-4 flex min-h-0 flex-1 flex-col" onValueChange={(v) => v === 'thread' && !thread.data && thread.refetch()}>
                <TabsList>
                    <TabsTrigger value="message">Message</TabsTrigger>
                    <TabsTrigger value="thread">Thread</TabsTrigger>
                    {m.attachments.length > 0 && (
                        <TabsTrigger value="attachments">
                            Attachments <span className="ms-1 font-mono text-[10px]">{m.attachments.length}</span>
                        </TabsTrigger>
                    )}
                </TabsList>

                <TabsContent value="message" className="min-h-0 flex-1">
                    <p className="mb-2 rounded border border-warning/30 bg-warning/5 px-3 py-1.5 text-[11px] text-muted-foreground">
                        Untrusted external content. Scripts are removed and the message renders in an isolated sandbox.
                    </p>
                    {m.has_remote_images && !m.remote_images_loaded && (
                        <div className="mb-2 flex items-center gap-2 rounded border px-3 py-1.5 text-xs text-muted-foreground">
                            <ImageOff className="size-3.5" /> Remote images were blocked to prevent tracking.
                            <Button variant="link" size="sm" className="h-auto p-0 text-xs" onClick={() => setRemoteImages(true)}>
                                Load images
                            </Button>
                        </div>
                    )}
                    {srcDoc ? (
                        <iframe
                            title="Message content"
                            sandbox="allow-popups allow-popups-to-escape-sandbox"
                            referrerPolicy="no-referrer"
                            srcDoc={srcDoc}
                            className="h-[62vh] w-full rounded-md border bg-white"
                        />
                    ) : (
                        <pre className="max-h-[62vh] overflow-auto rounded-md border bg-card p-4 font-sans text-sm leading-relaxed break-words whitespace-pre-wrap">{m.text || '(empty message)'}</pre>
                    )}
                </TabsContent>

                <TabsContent value="thread">
                    {thread.isFetching ? (
                        <Loading label="Searching this folder for related messages…" />
                    ) : thread.error ? (
                        <ErrorState error={thread.error} onRetry={() => thread.refetch()} />
                    ) : (
                        <ThreadList messages={threadMessages(thread.data?.data)} note={thread.data?.data?.note} currentUid={selection.uid} />
                    )}
                </TabsContent>

                <TabsContent value="attachments">
                    <ul className="space-y-2">
                        {m.attachments.map((a) => (
                            <li key={a.index} className="flex items-center gap-3 rounded-md border px-3 py-2 text-sm">
                                <Paperclip className="size-4 text-muted-foreground" />
                                <div className="min-w-0 flex-1">
                                    <p className="truncate">{a.filename}</p>
                                    <p className="font-mono text-[11px] text-muted-foreground">
                                        {a.content_type} · {bytes(a.size)} {a.inline && <Tone tone="muted" className="ms-1">inline</Tone>}
                                    </p>
                                </div>
                                <Button size="sm" variant="outline" asChild>
                                    <a href={attachmentUrl(a.index)} download rel="noopener">
                                        <Download className="size-3.5" /> Download
                                    </a>
                                </Button>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-3 text-xs text-muted-foreground">Attachments are always downloaded, never rendered in the browser. Scan unknown files before opening.</p>
                </TabsContent>
            </Tabs>
        </article>
    );
}
