import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import QRCode from 'qrcode';
import { Loader2, LogOut, Monitor, Moon, ShieldCheck, Sun } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { ConfirmDialog, CopyField, ErrorState, Field, KeyValue, Loading, PageHeader, SectionTitle, Tone } from '@/components/common';
import { ConnectionInstructions } from '@/components/ConnectionInstructions';
import { api, ApiError } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { bytes, formatDate, relativeTime } from '@/lib/format';
import { LOCALES, useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import type { Provider } from '@/lib/types';
import { cn } from '@/lib/utils';

interface SettingsResponse {
    settings: {
        mcp_enabled: boolean;
        mcp_oauth_enabled: boolean;
        approval_expire_hours: number;
        agent_attachment_max_bytes: number;
        block_remote_images: boolean;
        token_default_expiry_days: number;
        audit_retention_days: number;
    };
    system: {
        app_url: string;
        environment: string;
        debug: boolean;
        php_version: string;
        laravel_version: string;
        mcp_sdk_version: string;
        session_secure_cookie: boolean;
        session_encrypt: boolean;
        session_lifetime_minutes: number;
        mail_timeout_seconds: number;
        max_attachment_bytes: number;
        allow_private_mail_hosts: boolean;
        providers: Provider[];
    };
    mcp: {
        url: string;
        transport: string;
        auth: string;
        oauth_metadata_url: string | null;
        protocol_versions: string[];
        session_storage: string;
        rate_limit_per_minute: number;
        allowed_hosts: string[];
        instructions: string;
    };
}

function SecurityTab() {
    const { me, refresh } = useAuth();
    const qc = useQueryClient();
    const [pw, setPw] = useState({ current_password: '', password: '', password_confirmation: '' });
    const [tfaPassword, setTfaPassword] = useState('');
    const [setup, setSetup] = useState<{ secret: string; otpauth_uri: string; qr?: string } | null>(null);
    const [code, setCode] = useState('');
    const [recovery, setRecovery] = useState<string[] | null>(null);
    const [disableOpen, setDisableOpen] = useState(false);
    const [disablePassword, setDisablePassword] = useState('');

    const sessions = useQuery({
        queryKey: ['sessions'],
        queryFn: () => api.get<{ data: { id: string; ip_address: string | null; user_agent: string; last_activity: string; current: boolean }[] }>('settings/sessions'),
    });

    const changePw = useMutation({
        mutationFn: () => api.put('settings/password', pw),
        onSuccess: () => {
            setPw({ current_password: '', password: '', password_confirmation: '' });
            toast.success('Password changed. All other sessions were signed out.');
            sessions.refetch();
        },
    });
    const enable = useMutation({
        mutationFn: () => api.post<{ secret: string; otpauth_uri: string }>('settings/two-factor', { password: tfaPassword }),
        onSuccess: async (r) => {
            setTfaPassword('');
            const qr = await QRCode.toDataURL(r.otpauth_uri, { margin: 1, width: 200 }).catch(() => undefined);
            setSetup({ ...r, qr });
        },
    });
    const confirm = useMutation({
        mutationFn: () => api.post<{ recovery_codes: string[] }>('settings/two-factor/confirm', { code: code.replace(/\s/g, '') }),
        onSuccess: (r) => {
            setRecovery(r.recovery_codes);
            setSetup(null);
            setCode('');
            refresh();
            qc.invalidateQueries({ queryKey: ['overview'] });
            toast.success('Two-factor authentication enabled');
        },
    });
    const disable = useMutation({
        mutationFn: () => api.del('settings/two-factor', { password: disablePassword }),
        onSuccess: () => {
            setDisableOpen(false);
            setDisablePassword('');
            refresh();
            toast.success('Two-factor authentication disabled');
        },
    });
    const revoke = useMutation({
        mutationFn: (id: string | 'others') => (id === 'others' ? api.del('settings/sessions/others') : api.del(`settings/sessions/${id}`)),
        onSuccess: () => {
            toast.success('Session(s) signed out');
            sessions.refetch();
        },
        onError: (e) => toast.error(e.message),
    });

    const submitPw = (e: FormEvent) => {
        e.preventDefault();
        changePw.mutate();
    };

    return (
        <div className="grid gap-6 lg:grid-cols-2">
            <Card className="gap-0 py-0">
                <CardContent className="p-5">
                    <SectionTitle aside={me?.user?.two_factor_enabled ? <Tone tone="success">enabled</Tone> : <Tone tone="warning">off</Tone>}>Two-factor authentication</SectionTitle>
                    {recovery ? (
                        <div className="space-y-3">
                            <p className="text-sm">Store these single-use recovery codes somewhere safe. They are shown only once.</p>
                            <div className="grid grid-cols-2 gap-1.5 rounded-md border bg-muted/40 p-3 font-mono text-xs" dir="ltr">
                                {recovery.map((c) => <span key={c}>{c}</span>)}
                            </div>
                            <CopyField value={recovery.join('\n')} />
                            <Button size="sm" onClick={() => setRecovery(null)}>Done</Button>
                        </div>
                    ) : me?.user?.two_factor_enabled ? (
                        <div className="space-y-3">
                            <p className="text-sm text-muted-foreground">Sign-in requires a TOTP code from your authenticator app (or a recovery code).</p>
                            <Button variant="outline" className="text-destructive" onClick={() => setDisableOpen(true)}>Disable 2FA</Button>
                        </div>
                    ) : setup ? (
                        <form
                            className="space-y-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                confirm.mutate();
                            }}
                        >
                            <p className="text-sm">Scan with an authenticator app, then enter the 6-digit code.</p>
                            {setup.qr && <img src={setup.qr} alt="TOTP QR code" className="rounded-md border bg-white p-2" width={200} height={200} />}
                            <Field label="Or enter the secret manually">
                                <CopyField value={setup.secret} />
                            </Field>
                            <Field label="Code" error={confirm.error} name="code">
                                <Input dir="ltr" inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value)} className="w-40 font-mono tracking-[0.3em]" required />
                            </Field>
                            <div className="flex gap-2">
                                <Button type="submit" disabled={confirm.isPending}>{confirm.isPending && <Loader2 className="size-4 animate-spin" />} Confirm</Button>
                                <Button type="button" variant="ghost" onClick={() => setSetup(null)}>Cancel</Button>
                            </div>
                        </form>
                    ) : (
                        <form
                            className="space-y-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                enable.mutate();
                            }}
                        >
                            <p className="text-sm text-muted-foreground">Strongly recommended: this account controls every connected mailbox.</p>
                            <Field label="Confirm your password" error={enable.error} name="password">
                                <Input type="password" autoComplete="current-password" value={tfaPassword} onChange={(e) => setTfaPassword(e.target.value)} required />
                            </Field>
                            <Button type="submit" disabled={enable.isPending}>
                                {enable.isPending ? <Loader2 className="size-4 animate-spin" /> : <ShieldCheck className="size-4" />} Set up 2FA
                            </Button>
                        </form>
                    )}
                </CardContent>
            </Card>

            <Card className="gap-0 py-0">
                <CardContent className="p-5">
                    <SectionTitle>Change password</SectionTitle>
                    <form onSubmit={submitPw} className="space-y-3">
                        <Field label="Current password" error={changePw.error} name="current_password">
                            <Input type="password" autoComplete="current-password" required value={pw.current_password} onChange={(e) => setPw({ ...pw, current_password: e.target.value })} />
                        </Field>
                        <Field label="New password" error={changePw.error} name="password" hint="At least 12 characters with letters and numbers; checked against known breaches.">
                            <Input type="password" autoComplete="new-password" required value={pw.password} onChange={(e) => setPw({ ...pw, password: e.target.value })} />
                        </Field>
                        <Field label="Confirm new password">
                            <Input type="password" autoComplete="new-password" required value={pw.password_confirmation} onChange={(e) => setPw({ ...pw, password_confirmation: e.target.value })} />
                        </Field>
                        <Button type="submit" disabled={changePw.isPending}>{changePw.isPending && <Loader2 className="size-4 animate-spin" />} Update password</Button>
                    </form>
                </CardContent>
            </Card>

            <Card className="gap-0 py-0 lg:col-span-2">
                <CardContent className="p-5">
                    <SectionTitle
                        aside={
                            <Button size="sm" variant="outline" onClick={() => revoke.mutate('others')} disabled={revoke.isPending}>
                                <LogOut className="size-3.5" /> Sign out other sessions
                            </Button>
                        }
                    >
                        Active sessions
                    </SectionTitle>
                    {sessions.isLoading ? (
                        <Loading />
                    ) : sessions.error ? (
                        <ErrorState error={sessions.error} />
                    ) : (
                        <ul>
                            {sessions.data!.data.map((s) => (
                                <li key={s.id} className="flex flex-wrap items-center gap-3 border-b border-dashed py-2.5 text-sm last:border-0">
                                    <span className="font-mono text-xs">{s.ip_address ?? '—'}</span>
                                    <span className="min-w-0 flex-1 truncate text-xs text-muted-foreground">{s.user_agent}</span>
                                    <span className="font-mono text-[11px] text-muted-foreground">{relativeTime(s.last_activity)}</span>
                                    {s.current ? (
                                        <Tone tone="success">this device</Tone>
                                    ) : (
                                        <Button size="sm" variant="ghost" className="text-destructive" onClick={() => revoke.mutate(s.id)}>
                                            Sign out
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="mt-2 text-xs text-muted-foreground">Last sign-in: {formatDate(me?.user?.last_login_at)}</p>
                </CardContent>
            </Card>

            <ConfirmDialog
                open={disableOpen}
                onOpenChange={(o) => {
                    setDisableOpen(o);
                    if (!o) {
                        setDisablePassword('');
                        disable.reset();
                    }
                }}
                title="Disable two-factor authentication?"
                description="Your account will be protected by password only."
                confirmLabel="Disable"
                destructive
                pending={disable.isPending}
                onConfirm={() => disable.mutate()}
            >
                <Field label="Password" error={disable.error} name="password">
                    <Input type="password" autoComplete="current-password" value={disablePassword} onChange={(e) => setDisablePassword(e.target.value)} />
                </Field>
            </ConfirmDialog>
        </div>
    );
}

function DefaultsTab({ data }: { data: SettingsResponse }) {
    const qc = useQueryClient();
    const [s, setS] = useState(data.settings);
    useEffect(() => setS(data.settings), [data.settings]);
    const save = useMutation({
        mutationFn: () => api.put<{ settings: SettingsResponse['settings'] }>('settings', s),
        onSuccess: () => {
            toast.success('Settings saved');
            qc.invalidateQueries({ queryKey: ['settings'] });
        },
        onError: (e) => {
            if (!(e instanceof ApiError && Object.keys(e.errors).length)) toast.error(e.message);
        },
    });
    const dirty = JSON.stringify(s) !== JSON.stringify(data.settings);
    const num = (k: keyof SettingsResponse['settings']) => (e: React.ChangeEvent<HTMLInputElement>) => setS({ ...s, [k]: Number(e.target.value) });

    return (
        <Card className="gap-0 py-0">
            <CardContent className="space-y-6 p-5">
                <SectionTitle>Security defaults</SectionTitle>
                <label className="flex items-start gap-3 text-sm">
                    <Switch checked={s.mcp_enabled} onCheckedChange={(v) => setS({ ...s, mcp_enabled: v })} className="mt-0.5" />
                    <span>
                        MCP endpoint enabled
                        <span className="block text-xs text-muted-foreground">Kill switch: when off, every agent request is refused with 503 regardless of credentials.</span>
                    </span>
                </label>
                <label className="flex items-start gap-3 text-sm">
                    <Switch checked={s.mcp_oauth_enabled} onCheckedChange={(v) => setS({ ...s, mcp_oauth_enabled: v })} className="mt-0.5" />
                    <span>
                        Allow OAuth sign-in for MCP clients
                        <span className="block text-xs text-muted-foreground">
                            For hosted connectors (Claude.ai, ChatGPT and others) that cannot send a static token. Each connection waits for your approval on a consent screen and is bound to an agent you choose. Leave off if every client uses a bearer token: some clients switch to OAuth as soon as it is offered.
                        </span>
                    </span>
                </label>
                <label className="flex items-start gap-3 text-sm">
                    <Switch checked={s.block_remote_images} onCheckedChange={(v) => setS({ ...s, block_remote_images: v })} className="mt-0.5" />
                    <span>
                        Block remote images in the explorer
                        <span className="block text-xs text-muted-foreground">Prevents tracking pixels from confirming that you opened a message.</span>
                    </span>
                </label>
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Field label="Approval expiry (hours)" error={save.error} name="approval_expire_hours">
                        <Input type="number" min={1} max={720} value={s.approval_expire_hours} onChange={num('approval_expire_hours')} />
                    </Field>
                    <Field label="Default token expiry (days, 0 = never)" error={save.error} name="token_default_expiry_days">
                        <Input type="number" min={0} max={730} value={s.token_default_expiry_days} onChange={num('token_default_expiry_days')} />
                    </Field>
                    <Field label="Agent attachment cap (bytes)" error={save.error} name="agent_attachment_max_bytes" hint={bytes(s.agent_attachment_max_bytes)}>
                        <Input type="number" min={0} value={s.agent_attachment_max_bytes} onChange={num('agent_attachment_max_bytes')} />
                    </Field>
                    <Field label="Audit retention (days)" error={save.error} name="audit_retention_days" hint="Pruned by the optional hourly cron.">
                        <Input type="number" min={30} max={3650} value={s.audit_retention_days} onChange={num('audit_retention_days')} />
                    </Field>
                </div>
                <div className="flex justify-end gap-2">
                    <Button variant="ghost" disabled={!dirty} onClick={() => setS(data.settings)}>Reset</Button>
                    <Button disabled={!dirty || save.isPending} onClick={() => save.mutate()}>{save.isPending && <Loader2 className="size-4 animate-spin" />} Save</Button>
                </div>
            </CardContent>
        </Card>
    );
}

function AppearanceTab() {
    const { theme, setTheme } = useTheme();
    const { locale, setLocale, t } = useI18n();
    const options = [
        { key: 'light' as const, label: 'Light', icon: Sun },
        { key: 'dark' as const, label: 'Dark', icon: Moon },
        { key: 'system' as const, label: 'System', icon: Monitor },
    ];
    return (
        <Card className="gap-0 py-0">
            <CardContent className="space-y-6 p-5">
                <div>
                    <SectionTitle>{t('Theme')}</SectionTitle>
                    <div className="flex flex-wrap gap-2">
                        {options.map(({ key, label, icon: Icon }) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setTheme(key)}
                                className={cn('flex items-center gap-2 rounded-md border px-4 py-2 text-sm transition-colors', theme === key ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-accent/50')}
                            >
                                <Icon className="size-4" /> {t(label)}
                            </button>
                        ))}
                    </div>
                </div>
                <div>
                    <SectionTitle>{t('Language')}</SectionTitle>
                    <div className="flex flex-wrap gap-2">
                        {LOCALES.map((l) => (
                            <button
                                key={l.code}
                                type="button"
                                onClick={() => setLocale(l.code)}
                                className={cn('rounded-md border px-4 py-2 text-sm transition-colors', locale === l.code ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-accent/50')}
                            >
                                {l.label}
                            </button>
                        ))}
                    </div>
                    <p className="mt-2 text-xs text-muted-foreground">Arabic switches the layout to right-to-left. Translation coverage is partial; untranslated text falls back to English.</p>
                </div>
            </CardContent>
        </Card>
    );
}

export default function SettingsPage() {
    const { t } = useI18n();
    const q = useQuery({ queryKey: ['settings'], queryFn: () => api.get<SettingsResponse>('settings') });

    return (
        <>
            <PageHeader eyebrow="Configuration" title={t('Settings')} description="Owner authentication, security defaults, system configuration and MCP connection details." />
            <Tabs defaultValue="security">
                <TabsList className="mb-5 h-auto flex-wrap">
                    <TabsTrigger value="security">Owner security</TabsTrigger>
                    <TabsTrigger value="defaults">Security defaults</TabsTrigger>
                    <TabsTrigger value="mcp">MCP</TabsTrigger>
                    <TabsTrigger value="system">System</TabsTrigger>
                    <TabsTrigger value="appearance">Appearance</TabsTrigger>
                </TabsList>
                <TabsContent value="security"><SecurityTab /></TabsContent>
                <TabsContent value="appearance"><AppearanceTab /></TabsContent>
                {q.isLoading ? (
                    <Loading />
                ) : q.error ? (
                    <ErrorState error={q.error} onRetry={() => q.refetch()} />
                ) : (
                    <>
                        <TabsContent value="defaults"><DefaultsTab data={q.data!} /></TabsContent>
                        <TabsContent value="mcp">
                            <div className="grid gap-6 lg:grid-cols-2">
                                <Card className="gap-0 py-0">
                                    <CardContent className="p-5">
                                        <SectionTitle aside={q.data!.settings.mcp_enabled ? <Tone tone="success">enabled</Tone> : <Tone tone="danger">disabled</Tone>}>Endpoint</SectionTitle>
                                        <dl>
                                            <KeyValue label="URL" mono>{q.data!.mcp.url}</KeyValue>
                                            <KeyValue label="Transport">{q.data!.mcp.transport}</KeyValue>
                                            <KeyValue label="Auth" mono>{q.data!.mcp.auth}</KeyValue>
                                            <KeyValue label="Protocol versions" mono>{q.data!.mcp.protocol_versions.join(', ')}</KeyValue>
                                            <KeyValue label="Sessions">{q.data!.mcp.session_storage}</KeyValue>
                                            <KeyValue label="Rate limit" mono>{q.data!.mcp.rate_limit_per_minute}/min per credential</KeyValue>
                                            <KeyValue label="Allowed Host headers" mono>{q.data!.mcp.allowed_hosts.join(', ')}</KeyValue>
                                            <KeyValue label="OAuth for MCP" mono={!!q.data!.mcp.oauth_metadata_url}>{q.data!.mcp.oauth_metadata_url ?? 'Off: bearer tokens only. Enable it under Security.'}</KeyValue>
                                        </dl>
                                    </CardContent>
                                </Card>
                                <Card className="gap-0 py-0">
                                    <CardContent className="p-5">
                                        <SectionTitle>Server instructions sent to agents</SectionTitle>
                                        <pre className="max-h-80 overflow-auto rounded-md border bg-muted/30 p-3 font-mono text-[11px] leading-relaxed whitespace-pre-wrap">{q.data!.mcp.instructions}</pre>
                                    </CardContent>
                                </Card>
                                <Card className="gap-0 py-0 lg:col-span-2">
                                    <CardContent className="p-5">
                                        <SectionTitle>Client setup</SectionTitle>
                                        <ConnectionInstructions mcpUrl={q.data!.mcp.url} />
                                    </CardContent>
                                </Card>
                            </div>
                        </TabsContent>
                        <TabsContent value="system">
                            <Card className="gap-0 py-0">
                                <CardContent className="p-5">
                                    <SectionTitle>Runtime</SectionTitle>
                                    <dl>
                                        <KeyValue label="App URL" mono>{q.data!.system.app_url}</KeyValue>
                                        <KeyValue label="Environment">
                                            {q.data!.system.environment} {q.data!.system.debug && <Tone tone="danger" className="ms-1">debug on</Tone>}
                                        </KeyValue>
                                        <KeyValue label="PHP" mono>{q.data!.system.php_version}</KeyValue>
                                        <KeyValue label="Laravel" mono>{q.data!.system.laravel_version}</KeyValue>
                                        <KeyValue label="MCP SDK" mono>mcp/sdk {q.data!.system.mcp_sdk_version}</KeyValue>
                                        <KeyValue label="Session cookie">
                                            {q.data!.system.session_secure_cookie ? <Tone tone="success">secure</Tone> : <Tone tone="warning">not secure-only</Tone>}{' '}
                                            {q.data!.system.session_encrypt ? <Tone tone="success">encrypted</Tone> : <Tone tone="warning">unencrypted</Tone>} · {q.data!.system.session_lifetime_minutes} min
                                        </KeyValue>
                                        <KeyValue label="Mail timeout" mono>{q.data!.system.mail_timeout_seconds}s</KeyValue>
                                        <KeyValue label="Attachment limit" mono>{bytes(q.data!.system.max_attachment_bytes)}</KeyValue>
                                        <KeyValue label="Private mail hosts">
                                            {q.data!.system.allow_private_mail_hosts ? <Tone tone="warning">allowed (non-production)</Tone> : <Tone tone="success">blocked</Tone>}
                                        </KeyValue>
                                        <KeyValue label="OAuth providers">
                                            <div className="flex flex-wrap gap-1">
                                                {q.data!.system.providers.filter((p) => p.oauth).map((p) => (
                                                    <Tone key={p.key} tone={p.configured ? 'success' : 'muted'}>
                                                        {p.label}: {p.configured ? 'configured' : 'not configured'}
                                                    </Tone>
                                                ))}
                                            </div>
                                        </KeyValue>
                                    </dl>
                                </CardContent>
                            </Card>
                        </TabsContent>
                    </>
                )}
            </Tabs>
        </>
    );
}
