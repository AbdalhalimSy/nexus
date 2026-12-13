import { useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Bot, Check, Fingerprint, Loader2, Paperclip, RotateCcw, Send, ShieldAlert, X } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { ConfirmDialog, ErrorState, KeyValue, Loading, PageHeader, SectionTitle, StatusBadge, Tone } from '@/components/common';
import { api } from '@/lib/api';
import { addrList, bytes, formatDate } from '@/lib/format';
import type { SendRequestDetail } from '@/lib/types';

function htmlDoc(html: string) {
    return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'"><style>body{margin:16px;font:14px/1.55 system-ui,sans-serif;color:#1f1d1a;background:#fff;overflow-wrap:anywhere}img{max-width:100%}</style></head><body>${html}</body></html>`;
}

export default function ApprovalDetailPage() {
    const { id } = useParams<{ id: string }>();
    const qc = useQueryClient();
    const [note, setNote] = useState('');
    const [action, setAction] = useState<null | 'approve-send' | 'approve-only' | 'reject' | 'send' | 'rearm'>(null);
    const [notDelivered, setNotDelivered] = useState(false);

    const q = useQuery({ queryKey: ['approval', id], queryFn: () => api.get<{ data: SendRequestDetail }>(`approvals/${id}`), refetchInterval: (query) => (query.state.data?.data.status === 'sending' ? 3000 : false) });
    const r = q.data?.data;
    const srcDoc = useMemo(() => (r?.message.html ? htmlDoc(r.message.html) : null), [r]);

    const done = (msg: string) => {
        toast.success(msg);
        setAction(null);
        setNote('');
        qc.invalidateQueries({ queryKey: ['approval', id] });
        qc.invalidateQueries({ queryKey: ['approvals'] });
        qc.invalidateQueries({ queryKey: ['overview'] });
    };
    const fail = (e: Error) => {
        toast.error(e.message, { duration: 10_000 });
        setAction(null);
        qc.invalidateQueries({ queryKey: ['approval', id] });
    };

    const approve = useMutation({
        mutationFn: (sendNow: boolean) => api.post<{ data: { status: string } }>(`approvals/${id}/approve`, { payload_hash: r!.payload_hash, send_now: sendNow, note: note || null }),
        onSuccess: (res, sendNow) => done(sendNow ? (res.data.status === 'sent' ? 'Approved and sent' : `Approved — delivery ${res.data.status}`) : 'Approved. The agent (if permitted) or you can now send it.'),
        onError: fail,
    });
    const reject = useMutation({ mutationFn: () => api.post(`approvals/${id}/reject`, { note: note || null }), onSuccess: () => done('Request rejected'), onError: fail });
    const send = useMutation({
        mutationFn: async () => {
            if (r!.status === 'failed') await api.post(`approvals/${id}/rearm`, { confirm_not_delivered: false });
            return api.post<{ data: { status: string } }>(`approvals/${id}/send`);
        },
        onSuccess: (res) => done(res.data.status === 'sent' ? 'Sent' : `Delivery ${res.data.status}`),
        onError: fail,
    });
    const rearm = useMutation({
        mutationFn: () => api.post(`approvals/${id}/rearm`, { confirm_not_delivered: notDelivered }),
        onSuccess: () => done('Request re-armed as approved. You can send it again.'),
        onError: fail,
    });

    if (q.isLoading) return <Loading />;
    if (q.error || !r) return <ErrorState error={q.error} onRetry={() => q.refetch()} />;
    const m = r.message;
    const busy = approve.isPending || reject.isPending || send.isPending || rearm.isPending;

    return (
        <>
            <Link to="/approvals" className="mb-4 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground">
                <ArrowLeft className="size-3 rtl:rotate-180" /> All requests
            </Link>
            <PageHeader eyebrow={`send request · ${r.source}`} title={m.subject || '(no subject)'} description={r.next_step} actions={<StatusBadge status={r.status} />} />

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle aside={<Tone tone="info">exact payload</Tone>}>What will be sent</SectionTitle>
                            <dl>
                                <KeyValue label="From" mono>{addrList([m.from])}</KeyValue>
                                <KeyValue label="To" mono>{addrList(m.to) || '—'}</KeyValue>
                                {m.cc.length > 0 && <KeyValue label="Cc" mono>{addrList(m.cc)}</KeyValue>}
                                {m.bcc.length > 0 && <KeyValue label="Bcc" mono>{addrList(m.bcc)}</KeyValue>}
                                <KeyValue label="Subject">{m.subject || '(no subject)'}</KeyValue>
                                {m.in_reply_to && <KeyValue label="In-Reply-To" mono>{m.in_reply_to}</KeyValue>}
                                <KeyValue label="Message-ID" mono>{m.message_id}</KeyValue>
                            </dl>
                            <Tabs defaultValue="text" className="mt-4">
                                <TabsList>
                                    <TabsTrigger value="text">Plain text</TabsTrigger>
                                    {srcDoc && <TabsTrigger value="html">HTML</TabsTrigger>}
                                </TabsList>
                                <TabsContent value="text">
                                    <pre className="max-h-[50vh] overflow-auto rounded-md border bg-muted/30 p-4 font-sans text-sm leading-relaxed break-words whitespace-pre-wrap">{m.text || '(empty)'}</pre>
                                </TabsContent>
                                {srcDoc && (
                                    <TabsContent value="html">
                                        <iframe title="HTML body" sandbox="" referrerPolicy="no-referrer" srcDoc={srcDoc} className="h-[50vh] w-full rounded-md border bg-white" />
                                    </TabsContent>
                                )}
                            </Tabs>
                            {m.attachments.length > 0 && (
                                <div className="mt-4">
                                    <p className="mb-2 text-xs text-muted-foreground">Attachments ({m.attachments.length})</p>
                                    <ul className="space-y-1.5">
                                        {m.attachments.map((a, i) => (
                                            <li key={i} className="flex items-center gap-2 rounded border px-3 py-1.5 text-xs">
                                                <Paperclip className="size-3 text-muted-foreground" />
                                                <span className="flex-1 truncate">{a.filename}</span>
                                                <span className="font-mono text-muted-foreground">{a.content_type}</span>
                                                <span className="font-mono text-muted-foreground">{bytes(a.size)}</span>
                                                {a.sha256 && <span className="hidden font-mono text-[10px] text-muted-foreground/70 md:inline" title={a.sha256}>sha256 {a.sha256.slice(0, 10)}…</span>}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    {r.source === 'agent' && (
                        <Card className="gap-0 border-warning/30 py-0">
                            <CardContent className="p-5">
                                <SectionTitle aside={<Tone tone="warning">agent-authored</Tone>}>
                                    <Bot className="me-1 inline size-3" /> Review carefully
                                </SectionTitle>
                                <p className="text-sm text-muted-foreground">
                                    This message was composed by an agent that may have read untrusted email. Check recipients, links and attachments for anything you did not intend —
                                    prompt-injected mail can try to make agents exfiltrate data.
                                </p>
                                {m.context?.mode && m.context.mode !== 'new' && (
                                    <p className="mt-2 font-mono text-xs text-muted-foreground">
                                        {m.context.mode.replace('_', ' ')} of {m.context.source_folder} #{m.context.source_uid}
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    )}

                    {r.attempts.length > 0 && (
                        <Card className="gap-0 py-0">
                            <CardContent className="p-5">
                                <SectionTitle>Delivery attempts</SectionTitle>
                                <ul className="space-y-2">
                                    {r.attempts.map((a) => (
                                        <li key={a.number} className="rounded border p-3 text-xs">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-mono">#{a.number}</span>
                                                <StatusBadge status={a.outcome} />
                                                <span className="text-muted-foreground">by {a.triggered_by}</span>
                                                <span className="ms-auto font-mono text-muted-foreground">{formatDate(a.started_at)}</span>
                                            </div>
                                            {a.smtp_response && <p className="mt-2 font-mono break-words text-muted-foreground">{a.smtp_response}</p>}
                                            {a.error && <p className="mt-1 break-words text-destructive">{a.error}</p>}
                                        </li>
                                    ))}
                                </ul>
                            </CardContent>
                        </Card>
                    )}
                </div>

                <div className="space-y-6">
                    <Card className="gap-0 py-0">
                        <CardContent className="space-y-4 p-5">
                            <SectionTitle>Decision</SectionTitle>
                            {r.status === 'pending' && (
                                <>
                                    <div className="flex items-start gap-2 rounded-md border border-primary/30 bg-primary/5 p-3 text-xs">
                                        <Fingerprint className="mt-0.5 size-4 shrink-0 text-primary" />
                                        <div>
                                            Approving binds to payload hash
                                            <code className="mt-1 block font-mono text-[10px] break-all text-foreground" dir="ltr">{r.payload_hash}</code>
                                            If the stored payload changed in any way, approval fails.
                                        </div>
                                    </div>
                                    <Textarea value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} rows={2} placeholder="Optional note (visible to the agent)" />
                                    <div className="grid gap-2">
                                        <Button onClick={() => setAction('approve-send')} disabled={busy}>
                                            <Send className="size-4 rtl:-scale-x-100" /> Approve &amp; send now
                                        </Button>
                                        <Button variant="outline" onClick={() => setAction('approve-only')} disabled={busy}>
                                            <Check className="size-4" /> Approve only
                                        </Button>
                                        <Button variant="outline" className="text-destructive" onClick={() => setAction('reject')} disabled={busy}>
                                            <X className="size-4" /> Reject
                                        </Button>
                                    </div>
                                </>
                            )}
                            {r.status === 'approved' && (
                                <>
                                    <p className="text-sm text-muted-foreground">Approved. Send it now, or let an agent with “execute approved” permission deliver it.</p>
                                    <Button className="w-full" onClick={() => setAction('send')} disabled={busy}>
                                        <Send className="size-4 rtl:-scale-x-100" /> Send now
                                    </Button>
                                    <Button variant="outline" className="w-full text-destructive" onClick={() => setAction('reject')} disabled={busy}>
                                        <X className="size-4" /> Withdraw approval (reject)
                                    </Button>
                                </>
                            )}
                            {r.status === 'failed' && (
                                <>
                                    <p className="text-sm">Delivery failed before the message body was handed to the SMTP server, so a retry cannot create a duplicate.</p>
                                    <Button className="w-full" onClick={() => setAction('send')} disabled={busy}>
                                        <RotateCcw className="size-4" /> Retry delivery
                                    </Button>
                                </>
                            )}
                            {r.status === 'uncertain' && (
                                <div className="space-y-3">
                                    <div className="flex gap-2 rounded-md border border-warning/40 bg-warning/10 p-3 text-xs">
                                        <ShieldAlert className="size-4 shrink-0 text-warning" />
                                        <span>
                                            The connection failed after the message body was transmitted. It may already have been delivered. Check the Sent folder and the
                                            recipient before re-arming — SAYA Nexus never retries this automatically.
                                        </span>
                                    </div>
                                    <label className="flex items-start gap-2 text-sm">
                                        <Checkbox checked={notDelivered} onCheckedChange={(v) => setNotDelivered(v === true)} className="mt-0.5" />
                                        I verified the message was <strong>not</strong> delivered.
                                    </label>
                                    <Button variant="outline" className="w-full" disabled={!notDelivered || busy} onClick={() => setAction('rearm')}>
                                        <RotateCcw className="size-4" /> Re-arm for sending
                                    </Button>
                                </div>
                            )}
                            {r.status === 'sending' && (
                                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                                    <Loader2 className="size-4 animate-spin" /> Delivery in progress…
                                </p>
                            )}
                            {['sent', 'rejected', 'cancelled', 'expired'].includes(r.status) && <p className="text-sm text-muted-foreground">This request is closed. No further action is possible.</p>}
                        </CardContent>
                    </Card>

                    <Card className="gap-0 py-0">
                        <CardContent className="p-5">
                            <SectionTitle>Record</SectionTitle>
                            <dl>
                                <KeyValue label="Requested by">{r.source === 'agent' ? (r.agent ? <Link className="hover:text-primary" to={`/agents/${r.agent.id}`}>{r.agent.name}</Link> : 'deleted agent') : 'owner'}</KeyValue>
                                <KeyValue label="Account">{r.account ? <Link className="hover:text-primary" to={`/accounts/${r.account.id}`}>{r.account.email}</Link> : '—'}</KeyValue>
                                <KeyValue label="Created">{formatDate(r.created_at)}</KeyValue>
                                {r.expires_at && <KeyValue label="Expires">{formatDate(r.expires_at)}</KeyValue>}
                                {r.approved_at && <KeyValue label="Approved">{formatDate(r.approved_at)}{r.approver ? ` · ${r.approver}` : ''}</KeyValue>}
                                {r.rejected_at && <KeyValue label="Rejected">{formatDate(r.rejected_at)}</KeyValue>}
                                {r.sent_at && <KeyValue label="Sent">{formatDate(r.sent_at)}</KeyValue>}
                                <KeyValue label="Attempts" mono>{r.attempt_count}</KeyValue>
                                {r.decision_note && <KeyValue label="Note">{r.decision_note}</KeyValue>}
                                {r.last_error && <KeyValue label="Last error">{r.last_error}</KeyValue>}
                                <KeyValue label="Request ID" mono>{r.request_id}</KeyValue>
                                {r.approved_payload_hash && <KeyValue label="Approved hash" mono>{r.approved_payload_hash.slice(0, 16)}…</KeyValue>}
                            </dl>
                        </CardContent>
                    </Card>
                </div>
            </div>

            <ConfirmDialog
                open={action === 'approve-send'}
                onOpenChange={(o) => !o && setAction(null)}
                title="Approve and send?"
                description={<>Delivers this exact message to <strong dir="ltr">{addrList([...m.to, ...m.cc, ...m.bcc])}</strong> right now. Real email; cannot be recalled.</>}
                confirmLabel="Approve & send"
                pending={approve.isPending}
                onConfirm={() => approve.mutate(true)}
            />
            <ConfirmDialog
                open={action === 'approve-only'}
                onOpenChange={(o) => !o && setAction(null)}
                title="Approve without sending?"
                description="The request becomes approved. An agent with “execute approved send” permission may then deliver this exact payload, or you can send it later."
                confirmLabel="Approve"
                pending={approve.isPending}
                onConfirm={() => approve.mutate(false)}
            />
            <ConfirmDialog
                open={action === 'reject'}
                onOpenChange={(o) => !o && setAction(null)}
                title="Reject this request?"
                description="The request is closed permanently. The agent will see it as rejected (with your note, if any)."
                confirmLabel="Reject"
                destructive
                pending={reject.isPending}
                onConfirm={() => reject.mutate()}
            />
            <ConfirmDialog
                open={action === 'send'}
                onOpenChange={(o) => !o && setAction(null)}
                title="Send now?"
                description="Delivers the approved payload via SMTP. Real email; cannot be recalled."
                confirmLabel="Send"
                pending={send.isPending}
                onConfirm={() => send.mutate()}
            />
            <ConfirmDialog
                open={action === 'rearm'}
                onOpenChange={(o) => !o && setAction(null)}
                title="Re-arm this request?"
                description="Only do this if you are certain the earlier attempt did not reach the recipient. Re-arming makes a duplicate possible if it did."
                confirmLabel="Re-arm"
                destructive
                pending={rearm.isPending}
                onConfirm={() => rearm.mutate()}
            />
        </>
    );
}
