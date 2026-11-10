import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Field } from '@/components/common';
import { api, ApiError } from '@/lib/api';
import type { AccountDetail, Provider } from '@/lib/types';

export interface ProvidersResponse {
    providers: Provider[];
    imap_ports: number[];
    smtp_ports: number[];
    allow_plaintext: boolean;
}

export function useProviders() {
    return useQuery({ queryKey: ['providers'], queryFn: () => api.get<ProvidersResponse>('providers'), staleTime: 300_000 });
}

const PRESETS: Record<string, { imap_port: number; imap_encryption: string; smtp_port: number; smtp_encryption: string }> = {
    ssl: { imap_port: 993, imap_encryption: 'ssl', smtp_port: 465, smtp_encryption: 'ssl' },
    starttls: { imap_port: 993, imap_encryption: 'ssl', smtp_port: 587, smtp_encryption: 'starttls' },
};

type FormState = {
    name: string;
    email_address: string;
    from_name: string;
    imap_host: string;
    imap_port: number;
    imap_encryption: string;
    smtp_host: string;
    smtp_port: number;
    smtp_encryption: string;
    username: string;
    password: string;
    smtp_username: string;
    smtp_password: string;
    sent_folder: string;
    drafts_folder: string;
    read_only: boolean;
    disable_sending: boolean;
    save_to_sent: boolean;
};

export function AccountForm({ account, onSaved, onCancel }: { account?: AccountDetail; onSaved: (a: AccountDetail) => void; onCancel?: () => void }) {
    const qc = useQueryClient();
    const providers = useProviders();
    const isImap = !account || account.provider === 'imap';
    const [separateSmtp, setSeparateSmtp] = useState(!!account?.smtp_username);
    const [f, setF] = useState<FormState>({
        name: account?.name ?? '',
        email_address: account?.email_address ?? '',
        from_name: account?.from_name ?? '',
        imap_host: account?.imap_host ?? '',
        imap_port: account?.imap_port ?? 993,
        imap_encryption: account?.imap_encryption ?? 'ssl',
        smtp_host: account?.smtp_host ?? '',
        smtp_port: account?.smtp_port ?? 465,
        smtp_encryption: account?.smtp_encryption ?? 'ssl',
        username: account?.username ?? '',
        password: '',
        smtp_username: account?.smtp_username ?? '',
        smtp_password: '',
        sent_folder: account?.sent_folder ?? '',
        drafts_folder: account?.drafts_folder ?? '',
        read_only: account?.restrictions.read_only ?? false,
        disable_sending: account?.restrictions.disable_sending ?? false,
        save_to_sent: account?.restrictions.save_to_sent ?? true,
    });
    const set = <K extends keyof FormState>(k: K, v: FormState[K]) => setF((s) => ({ ...s, [k]: v }));

    const save = useMutation({
        mutationFn: () => {
            const body: Record<string, unknown> = {
                name: f.name,
                email_address: f.email_address,
                from_name: f.from_name || null,
                sent_folder: f.sent_folder || null,
                drafts_folder: f.drafts_folder || null,
                restrictions: { read_only: f.read_only, disable_sending: f.disable_sending, save_to_sent: f.save_to_sent },
            };
            if (isImap) {
                Object.assign(body, {
                    imap_host: f.imap_host.trim(),
                    imap_port: Number(f.imap_port),
                    imap_encryption: f.imap_encryption,
                    smtp_host: f.smtp_host.trim(),
                    smtp_port: Number(f.smtp_port),
                    smtp_encryption: f.smtp_encryption,
                    username: f.username || null,
                    smtp_username: separateSmtp ? f.smtp_username || null : null,
                });
                if (f.password) body.password = f.password;
                if (separateSmtp && f.smtp_password) body.smtp_password = f.smtp_password;
            }
            return account ? api.put<{ data: AccountDetail }>(`accounts/${account.id}`, body) : api.post<{ data: AccountDetail }>('accounts', body);
        },
        onSuccess: (res) => {
            setF((s) => ({ ...s, password: '', smtp_password: '' }));
            qc.invalidateQueries({ queryKey: ['accounts'] });
            qc.invalidateQueries({ queryKey: ['overview'] });
            qc.setQueryData(['account', res.data.id], { data: res.data });
            toast.success(account ? 'Account updated' : 'Account added — run the connection tests next');
            onSaved(res.data);
        },
        onError: (e) => {
            if (!(e instanceof ApiError && Object.keys(e.errors).length)) toast.error(e.message);
        },
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        save.mutate();
    };

    const encryptions = providers.data?.allow_plaintext ? ['ssl', 'starttls', 'none'] : ['ssl', 'starttls'];
    const err = save.error;

    return (
        <form onSubmit={submit} className="space-y-6" autoComplete="off">
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Display name" htmlFor="name" error={err} name="name">
                    <Input id="name" required maxLength={120} value={f.name} onChange={(e) => set('name', e.target.value)} placeholder="Work mailbox" />
                </Field>
                <Field label="Email address" htmlFor="email_address" error={err} name="email_address">
                    <Input id="email_address" dir="ltr" type="email" required value={f.email_address} onChange={(e) => set('email_address', e.target.value)} disabled={!isImap} />
                </Field>
                <Field label="From name (optional)" htmlFor="from_name" error={err} name="from_name">
                    <Input id="from_name" maxLength={120} value={f.from_name} onChange={(e) => set('from_name', e.target.value)} />
                </Field>
            </div>

            {isImap && (
                <>
                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                        <span>Presets:</span>
                        {Object.entries(PRESETS).map(([key, p]) => (
                            <Button key={key} type="button" variant="outline" size="sm" className="h-7 font-mono text-[11px]" onClick={() => setF((s) => ({ ...s, ...p }))}>
                                IMAP 993/SSL · SMTP {p.smtp_port}/{p.smtp_encryption.toUpperCase()}
                            </Button>
                        ))}
                    </div>
                    <fieldset className="grid gap-4 rounded-lg border p-4 sm:grid-cols-[1fr_7rem_8rem]">
                        <legend className="px-1 font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">Incoming · IMAP</legend>
                        <Field label="Host" htmlFor="imap_host" error={err} name="imap_host">
                            <Input id="imap_host" dir="ltr" required value={f.imap_host} onChange={(e) => set('imap_host', e.target.value)} placeholder="imap.example.com" />
                        </Field>
                        <Field label="Port" error={err} name="imap_port">
                            <Select value={String(f.imap_port)} onValueChange={(v) => set('imap_port', Number(v))}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{(providers.data?.imap_ports ?? [993, 143]).map((p) => <SelectItem key={p} value={String(p)}>{p}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <Field label="Security" error={err} name="imap_encryption">
                            <Select value={f.imap_encryption} onValueChange={(v) => set('imap_encryption', v)}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{encryptions.map((e) => <SelectItem key={e} value={e}>{e.toUpperCase()}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <Field label="Username (defaults to email)" htmlFor="username" error={err} name="username">
                            <Input id="username" dir="ltr" autoComplete="off" value={f.username} onChange={(e) => set('username', e.target.value)} />
                        </Field>
                        <div className="sm:col-span-2">
                            <Field
                                label={account?.has_password ? 'Password (leave blank to keep current)' : 'Password'}
                                htmlFor="password"
                                error={err}
                                name="password"
                                hint="Stored encrypted at rest. Never shown again, never exposed to agents."
                            >
                                <Input id="password" type="password" autoComplete="new-password" required={!account} value={f.password} onChange={(e) => set('password', e.target.value)} />
                            </Field>
                        </div>
                    </fieldset>

                    <fieldset className="grid gap-4 rounded-lg border p-4 sm:grid-cols-[1fr_7rem_8rem]">
                        <legend className="px-1 font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">Outgoing · SMTP</legend>
                        <Field label="Host" htmlFor="smtp_host" error={err} name="smtp_host">
                            <Input id="smtp_host" dir="ltr" required value={f.smtp_host} onChange={(e) => set('smtp_host', e.target.value)} placeholder="smtp.example.com" />
                        </Field>
                        <Field label="Port" error={err} name="smtp_port">
                            <Select value={String(f.smtp_port)} onValueChange={(v) => set('smtp_port', Number(v))}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{(providers.data?.smtp_ports ?? [465, 587]).map((p) => <SelectItem key={p} value={String(p)}>{p}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <Field label="Security" error={err} name="smtp_encryption">
                            <Select value={f.smtp_encryption} onValueChange={(v) => set('smtp_encryption', v)}>
                                <SelectTrigger className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>{encryptions.map((e) => <SelectItem key={e} value={e}>{e.toUpperCase()}</SelectItem>)}</SelectContent>
                            </Select>
                        </Field>
                        <label className="flex items-center gap-2 text-sm sm:col-span-3">
                            <Switch checked={separateSmtp} onCheckedChange={setSeparateSmtp} /> SMTP uses different credentials
                        </label>
                        {separateSmtp && (
                            <>
                                <Field label="SMTP username" htmlFor="smtp_username" error={err} name="smtp_username">
                                    <Input id="smtp_username" dir="ltr" value={f.smtp_username} onChange={(e) => set('smtp_username', e.target.value)} />
                                </Field>
                                <div className="sm:col-span-2">
                                    <Field label={account?.has_smtp_password ? 'SMTP password (blank keeps current)' : 'SMTP password'} htmlFor="smtp_password" error={err} name="smtp_password">
                                        <Input id="smtp_password" type="password" autoComplete="new-password" value={f.smtp_password} onChange={(e) => set('smtp_password', e.target.value)} />
                                    </Field>
                                </div>
                            </>
                        )}
                    </fieldset>
                </>
            )}

            <fieldset className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                <legend className="px-1 font-mono text-[10px] tracking-[0.18em] text-muted-foreground uppercase">Folders & restrictions</legend>
                <Field label="Sent folder (auto-detected on IMAP test)" htmlFor="sent_folder" error={err} name="sent_folder">
                    <Input id="sent_folder" dir="ltr" value={f.sent_folder} onChange={(e) => set('sent_folder', e.target.value)} placeholder="Sent" />
                </Field>
                <Field label="Drafts folder" htmlFor="drafts_folder" error={err} name="drafts_folder">
                    <Input id="drafts_folder" dir="ltr" value={f.drafts_folder} onChange={(e) => set('drafts_folder', e.target.value)} placeholder="Drafts" />
                </Field>
                <div className="space-y-3 sm:col-span-2">
                    <label className="flex items-start gap-3 text-sm">
                        <Switch checked={f.read_only} onCheckedChange={(v) => set('read_only', v)} className="mt-0.5" />
                        <span>
                            Read-only <span className="block text-xs text-muted-foreground">Agents can never flag, move, draft or send for this account, regardless of grants.</span>
                        </span>
                    </label>
                    <label className="flex items-start gap-3 text-sm">
                        <Switch checked={f.disable_sending} onCheckedChange={(v) => set('disable_sending', v)} className="mt-0.5" />
                        <span>
                            Disable sending <span className="block text-xs text-muted-foreground">Blocks every send path (dashboard and agents).</span>
                        </span>
                    </label>
                    <label className="flex items-start gap-3 text-sm">
                        <Switch checked={f.save_to_sent} onCheckedChange={(v) => set('save_to_sent', v)} className="mt-0.5" />
                        <span>
                            Append sent mail to the Sent folder{' '}
                            <span className="block text-xs text-muted-foreground">Turn off for providers that store sent mail automatically (Gmail, Microsoft 365).</span>
                        </span>
                    </label>
                </div>
            </fieldset>

            <div className="flex justify-end gap-2">
                {onCancel && (
                    <Button type="button" variant="ghost" onClick={onCancel}>
                        Cancel
                    </Button>
                )}
                <Button type="submit" disabled={save.isPending}>
                    {save.isPending && <Loader2 className="size-4 animate-spin" />}
                    {account ? 'Save changes' : 'Add account'}
                </Button>
            </div>
        </form>
    );
}
