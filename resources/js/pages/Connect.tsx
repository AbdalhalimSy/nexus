import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ArrowRight, Bot, Check, ExternalLink, Loader2, Plus, ShieldCheck, TriangleAlert, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { LogoMark } from '@/components/Logo';
import { ErrorState, Loading } from '@/components/common';
import { api } from '@/lib/api';
import { cn } from '@/lib/utils';

interface ConsentRequest {
    client: { name: string; client_uri: string | null; registered_at: string | null };
    redirect: { scheme: string | null; host: string | null };
    suggested_agent_name: string;
    suggested_client_type: string;
    agents: { id: string; name: string; client_type: string | null; accounts: number }[];
}

/** OAuth consent screen for an MCP client asking to connect. Opened from /oauth/authorize. */
export default function ConnectPage() {
    const { id = '' } = useParams();
    const q = useQuery({ queryKey: ['oauth-request', id], queryFn: () => api.get<{ data: ConsentRequest }>(`oauth-requests/${id}`), retry: false });
    const [choice, setChoice] = useState<string>('new');
    const [name, setName] = useState('');
    const [leaving, setLeaving] = useState(false);
    const r = q.data?.data;

    useEffect(() => {
        if (r && !name) setName(r.suggested_agent_name);
    }, [r, name]);

    const go = (url: string) => {
        setLeaving(true);
        window.location.assign(url);
    };
    const approve = useMutation({
        mutationFn: () =>
            api.post<{ redirect: string }>(`oauth-requests/${id}/approve`, choice === 'new' ? { new_agent_name: name.trim(), client_type: r?.suggested_client_type } : { agent_id: choice }),
        onSuccess: (d) => go(d.redirect),
    });
    const deny = useMutation({ mutationFn: () => api.post<{ redirect: string }>(`oauth-requests/${id}/deny`, {}), onSuccess: (d) => go(d.redirect) });
    const busy = approve.isPending || deny.isPending || leaving;
    const external = r?.redirect.scheme === 'https' || r?.redirect.scheme === 'http';

    return (
        <div className="grain relative flex min-h-screen items-center justify-center px-6 py-16">
            <div aria-hidden className="absolute start-1/2 top-24 size-[26rem] -translate-x-1/2 rounded-full bg-primary/10 blur-3xl" />
            <div className="rise relative w-full max-w-lg">
                <div className="mb-6 flex items-center gap-2.5">
                    <LogoMark className="size-8 text-primary" />
                    <p className="font-mono text-[11px] tracking-[0.2em] text-primary uppercase">SAYA Nexus</p>
                </div>

                {q.isLoading && <Loading />}
                {q.isError && (
                    <div className="space-y-4">
                        <h1 className="font-display text-4xl">Request expired</h1>
                        <ErrorState error={q.error} />
                        <p className="text-sm text-muted-foreground">Go back to your AI client and connect again. Sign-in requests are valid for 15 minutes.</p>
                        <Link to="/" className="text-sm text-primary underline-offset-4 hover:underline">Go to the dashboard</Link>
                    </div>
                )}

                {r && (
                    <div className="space-y-6">
                        <div>
                            <h1 className="font-display text-4xl leading-tight">
                                Connect <span className="text-primary italic">{r.client.name}</span>?
                            </h1>
                            <p className="mt-3 text-sm leading-relaxed text-muted-foreground">
                                This MCP client wants to use your mail through SAYA Nexus. It will act as the agent you choose below, with only that agent’s mailbox permissions. Sending still needs your approval for every message.
                            </p>
                        </div>

                        <div className="rounded-lg border bg-card p-4 text-sm">
                            <div className="flex items-center justify-between gap-3">
                                <span className="text-muted-foreground">You’ll return to</span>
                                <span className="flex items-center gap-1.5 font-mono text-xs">
                                    {r.redirect.scheme}://{r.redirect.host || '…'}
                                    {r.client.client_uri && (
                                        <a href={r.client.client_uri} target="_blank" rel="noopener noreferrer nofollow" className="text-muted-foreground hover:text-primary" aria-label="Client website">
                                            <ExternalLink className="size-3" />
                                        </a>
                                    )}
                                </span>
                            </div>
                            {!external && (
                                <p className="mt-2 flex gap-2 text-xs text-muted-foreground">
                                    <TriangleAlert className="mt-0.5 size-3.5 shrink-0 text-warning" />
                                    A desktop app on this computer will receive the sign-in. Only continue if you started this from that app.
                                </p>
                            )}
                            <p className="mt-2 text-xs text-muted-foreground">Only continue if you just asked this client to connect. If you did not, deny.</p>
                        </div>

                        <fieldset className="space-y-2">
                            <legend className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">Connect as</legend>
                            <label className={cn('flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition-colors', choice === 'new' ? 'border-primary bg-primary/5' : 'hover:border-primary/40')}>
                                <input type="radio" name="agent" className="mt-1 accent-[var(--primary)]" checked={choice === 'new'} onChange={() => setChoice('new')} />
                                <span className="flex-1">
                                    <span className="flex items-center gap-1.5 text-sm font-medium"><Plus className="size-3.5" /> A new agent</span>
                                    <span className="mt-0.5 block text-xs text-muted-foreground">Starts with no mailbox access. You grant mailboxes afterwards in Permissions.</span>
                                    {choice === 'new' && <Input className="mt-2" value={name} maxLength={120} onChange={(e) => setName(e.target.value)} aria-label="Agent name" />}
                                </span>
                            </label>
                            {r.agents.map((a) => (
                                <label key={a.id} className={cn('flex cursor-pointer items-center gap-3 rounded-lg border p-3 transition-colors', choice === a.id ? 'border-primary bg-primary/5' : 'hover:border-primary/40')}>
                                    <input type="radio" name="agent" className="accent-[var(--primary)]" checked={choice === a.id} onChange={() => setChoice(a.id)} />
                                    <Bot className="size-4 text-muted-foreground" />
                                    <span className="flex-1 text-sm">{a.name}</span>
                                    <span className="font-mono text-[11px] text-muted-foreground">{a.accounts} {a.accounts === 1 ? 'mailbox' : 'mailboxes'}</span>
                                </label>
                            ))}
                        </fieldset>

                        {(approve.isError || deny.isError) && <ErrorState error={approve.error ?? deny.error} />}

                        <div className="flex flex-col gap-2 sm:flex-row-reverse">
                            <Button className="flex-1" disabled={busy || (choice === 'new' && !name.trim())} onClick={() => approve.mutate()}>
                                {approve.isPending || leaving ? <Loader2 className="size-4 animate-spin" /> : <Check className="size-4" />} Allow and connect
                            </Button>
                            <Button variant="outline" className="flex-1" disabled={busy} onClick={() => deny.mutate()}>
                                <X className="size-4" /> Deny
                            </Button>
                        </div>

                        <p className="flex items-center gap-2 text-xs text-muted-foreground">
                            <ShieldCheck className="size-3.5 text-primary" />
                            You can revoke this connection at any time from the agent’s page.
                            <Link to="/agents" className="inline-flex items-center gap-0.5 text-primary hover:underline">
                                Agents <ArrowRight className="size-3" />
                            </Link>
                        </p>
                    </div>
                )}
            </div>
        </div>
    );
}
