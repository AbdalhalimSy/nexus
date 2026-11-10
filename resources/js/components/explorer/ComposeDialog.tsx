import { useEffect, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, Paperclip, Save, Send, X } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { ConfirmDialog, Field } from '@/components/common';
import { api, ApiError, newIdempotencyKey } from '@/lib/api';
import { bytes } from '@/lib/format';
import type { Account, Draft, MailAddress } from '@/lib/types';

export type ComposeMode = 'new' | 'reply' | 'reply_all' | 'forward';

export interface ComposeInit {
    mode: ComposeMode;
    accountId?: string;
    folder?: string;
    uid?: number;
    to?: string;
    cc?: string;
    subject?: string;
    body?: string;
    draft?: Draft;
}

const list = (a: MailAddress[] | undefined) => (a ?? []).map((x) => x.email).join(', ');

export function ComposeDialog({ init, accounts, onClose }: { init: ComposeInit | null; accounts: Account[]; onClose: () => void }) {
    const qc = useQueryClient();
    const sendable = accounts.filter((a) => a.status === 'active' && a.has_credentials);
    const [accountId, setAccountId] = useState('');
    const [to, setTo] = useState('');
    const [cc, setCc] = useState('');
    const [bcc, setBcc] = useState('');
    const [subject, setSubject] = useState('');
    const [body, setBody] = useState('');
    const [files, setFiles] = useState<File[]>([]);
    const [includeAttachments, setIncludeAttachments] = useState(false);
    const [draftId, setDraftId] = useState<string | null>(null);
    const [confirmSend, setConfirmSend] = useState(false);
    const idempotencyKey = useRef(newIdempotencyKey());
    const fileInput = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (!init) return;
        const d = init.draft;
        setAccountId(d?.account_id ?? init.accountId ?? sendable[0]?.id ?? '');
        setTo(d ? list(d.to) : init.to ?? '');
        setCc(d ? list(d.cc) : init.cc ?? '');
        setBcc(d ? list(d.bcc) : '');
        setSubject(d ? d.subject ?? '' : init.subject ?? '');
        setBody(d ? d.body_text ?? '' : init.body ?? '');
        setFiles([]);
        setIncludeAttachments(!!d?.reference?.include_attachments);
        setDraftId(d?.draft_id ?? null);
        idempotencyKey.current = newIdempotencyKey();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [init]);

    const mode: ComposeMode = (init?.draft?.reference?.mode as ComposeMode) ?? init?.mode ?? 'new';
    const reference =
        init?.draft?.reference ?? (mode !== 'new' && init?.folder && init?.uid ? { mode, folder: init.folder, uid: init.uid, include_attachments: includeAttachments } : null);
    const account = accounts.find((a) => a.id === accountId);

    const saveDraft = useMutation({
        mutationFn: () => {
            const payload = { to, cc, bcc, subject, body_text: body, reference: reference ? { ...reference, include_attachments: includeAttachments } : null };
            return draftId
                ? api.put<{ data: Draft }>(`drafts/${draftId}`, payload)
                : api.post<{ data: Draft }>('drafts', { account_id: accountId, ...payload });
        },
        onSuccess: (res) => {
            setDraftId(res.data.draft_id);
            qc.invalidateQueries({ queryKey: ['drafts'] });
            toast.success('Draft saved in SAYA Nexus');
        },
        onError: (e) => toast.error(e.message),
    });

    const send = useMutation({
        mutationFn: async () => {
            const fd = new FormData();
            fd.append('account_id', accountId);
            fd.append('idempotency_key', idempotencyKey.current);
            if (draftId) {
                // Persist latest edits so the server sends exactly what is on screen.
                await api.put(`drafts/${draftId}`, { to, cc, bcc, subject, body_text: body, reference: reference ? { ...reference, include_attachments: includeAttachments } : null });
                fd.append('draft_id', draftId);
            } else {
                fd.append('to', to);
                fd.append('cc', cc);
                fd.append('bcc', bcc);
                fd.append('subject', subject);
                fd.append('body_text', body);
                fd.append('mode', mode);
                if (reference) {
                    fd.append('folder', reference.folder);
                    fd.append('uid', String(reference.uid));
                    fd.append('include_attachments', includeAttachments ? '1' : '0');
                }
            }
            files.forEach((f) => fd.append('attachments[]', f));
            return api.post<{ message: string; data: { status: string } }>('compose', fd);
        },
        onSuccess: (res) => {
            toast.success(res.message);
            qc.invalidateQueries({ queryKey: ['drafts'] });
            qc.invalidateQueries({ queryKey: ['approvals'] });
            setConfirmSend(false);
            onClose();
        },
        onError: (e) => {
            setConfirmSend(false);
            // A 422 with a recorded request (uncertain/failed) must not be retried with a new key silently.
            toast.error(e.message, { duration: 10_000 });
            if (e instanceof ApiError && /uncertain/i.test(e.message)) onClose();
        },
    });

    const totalBytes = files.reduce((n, f) => n + f.size, 0);
    const modeLabel = { new: 'New message', reply: 'Reply', reply_all: 'Reply all', forward: 'Forward' }[mode];

    return (
        <Dialog open={!!init} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[94vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle className="font-display text-3xl font-normal">{modeLabel}</DialogTitle>
                    <DialogDescription>
                        Sending from the dashboard is owner-approved by definition and goes out immediately after you confirm. {mode !== 'new' && 'The original message is quoted below your text automatically.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <Field label="From">
                        <Select value={accountId} onValueChange={setAccountId} disabled={mode !== 'new' || !!draftId}>
                            <SelectTrigger className="w-full"><SelectValue placeholder="Choose an account" /></SelectTrigger>
                            <SelectContent>
                                {sendable.map((a) => (
                                    <SelectItem key={a.id} value={a.id} disabled={a.restrictions.disable_sending}>
                                        {a.name} · {a.email_address} {a.restrictions.disable_sending ? '(sending disabled)' : ''}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="To" error={send.error} name="to" hint={mode.startsWith('reply') ? 'Blank = original sender.' : 'Comma-separated addresses.'}>
                            <Input dir="ltr" value={to} onChange={(e) => setTo(e.target.value)} placeholder="name@example.com" />
                        </Field>
                        <Field label="Cc" error={send.error} name="cc" hint={mode === 'reply_all' ? 'Original recipients are added automatically.' : undefined}>
                            <Input dir="ltr" value={cc} onChange={(e) => setCc(e.target.value)} />
                        </Field>
                        <Field label="Bcc" error={send.error} name="bcc">
                            <Input dir="ltr" value={bcc} onChange={(e) => setBcc(e.target.value)} />
                        </Field>
                        <Field label="Subject" error={send.error} name="subject" hint={mode !== 'new' ? 'Blank = "Re:/Fwd:" + original subject.' : undefined}>
                            <Input value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={900} />
                        </Field>
                    </div>
                    <Field label="Message" error={send.error} name="body_text">
                        <Textarea value={body} onChange={(e) => setBody(e.target.value)} rows={12} className="font-[inherit] leading-relaxed" />
                    </Field>

                    {mode === 'forward' && (
                        <label className="flex items-center gap-2 text-sm">
                            <Switch checked={includeAttachments} onCheckedChange={setIncludeAttachments} /> Include the original attachments
                        </label>
                    )}

                    <div className="space-y-2">
                        <div className="flex items-center gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={() => fileInput.current?.click()}>
                                <Paperclip className="size-3.5" /> Attach files
                            </Button>
                            <span className="text-xs text-muted-foreground">Up to 10 files. Executable types are blocked.</span>
                            <input
                                ref={fileInput}
                                type="file"
                                multiple
                                className="hidden"
                                onChange={(e) => {
                                    setFiles((cur) => [...cur, ...Array.from(e.target.files ?? [])].slice(0, 10));
                                    e.target.value = '';
                                }}
                            />
                        </div>
                        {files.length > 0 && (
                            <ul className="space-y-1">
                                {files.map((f, i) => (
                                    <li key={i} className="flex items-center gap-2 rounded border px-2 py-1 text-xs">
                                        <Paperclip className="size-3 text-muted-foreground" />
                                        <span className="flex-1 truncate">{f.name}</span>
                                        <span className="font-mono text-muted-foreground">{bytes(f.size)}</span>
                                        <button type="button" onClick={() => setFiles((cur) => cur.filter((_, j) => j !== i))} aria-label="Remove">
                                            <X className="size-3" />
                                        </button>
                                    </li>
                                ))}
                                <li className="text-end font-mono text-[11px] text-muted-foreground">total {bytes(totalBytes)}</li>
                            </ul>
                        )}
                        {files.length > 0 && <p className="text-xs text-muted-foreground">Note: drafts are stored without uploaded files; attach files right before sending.</p>}
                    </div>
                </div>

                <div className="flex flex-wrap items-center justify-end gap-2 pt-2">
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button variant="outline" onClick={() => saveDraft.mutate()} disabled={!accountId || saveDraft.isPending}>
                        {saveDraft.isPending ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />} Save draft
                    </Button>
                    <Button onClick={() => setConfirmSend(true)} disabled={!accountId || account?.restrictions.disable_sending || send.isPending}>
                        <Send className="size-4 rtl:-scale-x-100" /> Send
                    </Button>
                </div>
            </DialogContent>

            <ConfirmDialog
                open={confirmSend}
                onOpenChange={setConfirmSend}
                title="Send this message now?"
                description={
                    <>
                        From <strong>{account?.email_address}</strong>
                        {to ? <> to <strong dir="ltr">{to}</strong></> : mode.startsWith('reply') ? ' to the original sender' : ''}. This delivers real email and cannot be undone.
                    </>
                }
                confirmLabel="Send now"
                pending={send.isPending}
                onConfirm={() => send.mutate()}
            />
        </Dialog>
    );
}
