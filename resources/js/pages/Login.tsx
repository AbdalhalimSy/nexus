import { useState, type FormEvent } from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, ShieldCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Field } from '@/components/common';
import { LogoMark } from '@/components/Logo';
import { api, ApiError } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useI18n } from '@/lib/i18n';

export default function LoginPage() {
    const { me, loading } = useAuth();
    const { t } = useI18n();
    const qc = useQueryClient();
    const navigate = useNavigate();
    const location = useLocation();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [useRecovery, setUseRecovery] = useState(false);
    const [stage, setStage] = useState<'password' | 'two-factor' | null>(null);

    // Where to go after signing in: the page that sent us here (e.g. an OAuth consent screen).
    const from = (location.state as { from?: string } | null)?.from;
    const target = from && from.startsWith('/') && !from.startsWith('//') && from !== '/login' ? from : '/';

    const done = async () => {
        await qc.invalidateQueries({ queryKey: ['me'] });
        navigate(target, { replace: true });
    };

    const login = useMutation({
        mutationFn: () => api.post<{ two_factor?: boolean }>('auth/login', { email, password }),
        onSuccess: async (res) => {
            setPassword('');
            if (res.two_factor) setStage('two-factor');
            else await done();
        },
    });

    const verify = useMutation({
        mutationFn: () => api.post('auth/two-factor', useRecovery ? { recovery_code: code.trim() } : { code: code.replace(/\s/g, '') }),
        onSuccess: done,
        onError: (e) => {
            if (e instanceof ApiError && /expired/i.test(e.field('code') ?? '')) setStage('password');
        },
    });

    if (loading) return null;
    if (me?.authenticated) return <Navigate to={target} replace />;
    const currentStage = stage ?? (me?.two_factor_pending ? 'two-factor' : 'password');

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (currentStage === 'password') login.mutate();
        else verify.mutate();
    };

    const error = currentStage === 'password' ? login.error : verify.error;
    const pending = login.isPending || verify.isPending;

    return (
        <div className="grain relative grid min-h-screen lg:grid-cols-[1.1fr_1fr]">
            <section className="relative hidden overflow-hidden border-e bg-sidebar lg:block">
                <div
                    aria-hidden
                    className="absolute inset-0 opacity-[0.55]"
                    style={{
                        backgroundImage:
                            'linear-gradient(var(--border) 1px, transparent 1px), linear-gradient(90deg, var(--border) 1px, transparent 1px)',
                        backgroundSize: '56px 56px',
                        maskImage: 'radial-gradient(ellipse at 30% 40%, black 10%, transparent 70%)',
                    }}
                />
                <div aria-hidden className="absolute -start-24 top-1/3 size-[28rem] rounded-full bg-primary/15 blur-3xl" />
                <div className="relative flex h-full flex-col justify-between p-12">
                    <div className="flex items-center gap-3">
                        <LogoMark className="size-10 text-primary" />
                        <p className="font-mono text-[11px] tracking-[0.2em] text-primary uppercase">SAYA Nexus</p>
                    </div>
                    <div className="rise max-w-lg">
                        <h1 className="font-display text-6xl leading-[0.95]">
                            One owner.
                            <br />
                            <span className="text-primary italic">Every inbox.</span>
                            <br />
                            Agents on a leash.
                        </h1>
                        <p className="mt-6 max-w-md text-sm leading-relaxed text-muted-foreground">
                            SAYA Nexus brokers your mailboxes to AI agents over MCP — with explicit per-account permissions, immutable send approvals, and a full audit
                            trail.
                        </p>
                    </div>
                    <div className="flex gap-6 font-mono text-[10px] tracking-widest text-muted-foreground uppercase">
                        <span>Default deny</span>
                        <span>Owner approval</span>
                        <span>Audited</span>
                    </div>
                </div>
            </section>

            <section className="relative z-10 flex items-center justify-center px-6 py-16">
                <form onSubmit={submit} className="rise w-full max-w-sm space-y-6">
                    <div>
                        <div className="flex items-center gap-2.5">
                            <LogoMark className="size-8 text-primary" />
                            <p className="font-mono text-[11px] tracking-[0.2em] text-primary uppercase">SAYA Nexus</p>
                        </div>
                        <h2 className="mt-2 font-display text-4xl">{currentStage === 'password' ? t('Sign in') : 'Verify it’s you'}</h2>
                        <p className="mt-2 text-sm text-muted-foreground">
                            {currentStage === 'password'
                                ? 'Owner access only. There is no public registration.'
                                : useRecovery
                                  ? 'Enter one of your single-use recovery codes.'
                                  : 'Enter the 6-digit code from your authenticator app.'}
                        </p>
                    </div>

                    {currentStage === 'password' ? (
                        <>
                            <Field label={t('Email')} htmlFor="email" error={error} name="email">
                                <Input id="email" type="email" autoComplete="username" required value={email} onChange={(e) => setEmail(e.target.value)} autoFocus />
                            </Field>
                            <Field label={t('Password')} htmlFor="password" error={error} name="password">
                                <Input id="password" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
                            </Field>
                        </>
                    ) : (
                        <Field label={useRecovery ? 'Recovery code' : 'Authentication code'} htmlFor="code" error={error} name="code">
                            <Input
                                id="code"
                                dir="ltr"
                                inputMode={useRecovery ? 'text' : 'numeric'}
                                autoComplete="one-time-code"
                                required
                                value={code}
                                onChange={(e) => setCode(e.target.value)}
                                className="font-mono tracking-[0.3em]"
                                autoFocus
                            />
                        </Field>
                    )}

                    {error && !(error instanceof ApiError && Object.keys(error.errors).length) && <p className="text-sm text-destructive">{error.message}</p>}

                    <Button type="submit" className="w-full" disabled={pending}>
                        {pending ? <Loader2 className="size-4 animate-spin" /> : currentStage === 'two-factor' && <ShieldCheck className="size-4" />}
                        {currentStage === 'password' ? t('Sign in') : 'Verify'}
                    </Button>

                    {currentStage === 'two-factor' && (
                        <button
                            type="button"
                            className="w-full text-center text-xs text-muted-foreground underline-offset-4 hover:underline"
                            onClick={() => {
                                setUseRecovery(!useRecovery);
                                setCode('');
                            }}
                        >
                            {useRecovery ? 'Use authenticator code instead' : 'Use a recovery code'}
                        </button>
                    )}
                </form>
            </section>
        </div>
    );
}
