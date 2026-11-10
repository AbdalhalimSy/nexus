import { useState, type ReactNode } from 'react';
import { AlertTriangle, Check, Copy, Inbox, Loader2 } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Label } from '@/components/ui/label';
import { useI18n } from '@/lib/i18n';
import { ApiError } from '@/lib/api';
import { cn } from '@/lib/utils';
import type { Health } from '@/lib/types';

export function PageHeader({ title, eyebrow, description, actions }: { title: string; eyebrow?: string; description?: ReactNode; actions?: ReactNode }) {
    return (
        <header className="rise mb-8">
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    {eyebrow && <p className="mb-1 font-mono text-[11px] tracking-[0.18em] text-primary uppercase">{eyebrow}</p>}
                    <h1 className="font-display text-4xl leading-none md:text-[2.75rem]">{title}</h1>
                    {description && <p className="mt-3 max-w-2xl text-sm text-muted-foreground">{description}</p>}
                </div>
                {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
            </div>
            <div className="rule-brass mt-6" />
        </header>
    );
}

const toneClasses: Record<string, string> = {
    success: 'border-success/30 bg-success/10 text-success',
    warning: 'border-warning/40 bg-warning/10 text-warning',
    danger: 'border-destructive/35 bg-destructive/10 text-destructive',
    info: 'border-primary/35 bg-primary/10 text-primary',
    muted: 'border-border bg-muted text-muted-foreground',
};

export function Tone({ tone, children, className }: { tone: keyof typeof toneClasses; children: ReactNode; className?: string }) {
    return (
        <Badge variant="outline" className={cn('font-mono text-[11px] font-normal tracking-wide uppercase', toneClasses[tone], className)}>
            {children}
        </Badge>
    );
}

const statusTone: Record<string, keyof typeof toneClasses> = {
    active: 'success',
    ok: 'success',
    sent: 'success',
    success: 'success',
    approved: 'info',
    sending: 'info',
    pending: 'warning',
    uncertain: 'warning',
    suspended: 'warning',
    disabled: 'muted',
    disconnected: 'muted',
    unknown: 'muted',
    cancelled: 'muted',
    expired: 'muted',
    rejected: 'danger',
    failed: 'danger',
    error: 'danger',
    denied: 'danger',
    revoked: 'danger',
};

export function StatusBadge({ status }: { status: string }) {
    const { t } = useI18n();
    const label = status.charAt(0).toUpperCase() + status.slice(1);
    return <Tone tone={statusTone[status] ?? 'muted'}>{t(label)}</Tone>;
}

export function HealthDot({ health, label }: { health: Health; label?: string }) {
    const color = health === 'ok' ? 'text-success' : health === 'error' ? 'text-destructive' : 'text-muted-foreground/60';
    return (
        <span className="inline-flex items-center gap-2 text-xs text-muted-foreground">
            <span className={cn('signal-dot bg-current', color)} />
            {label && <span className="font-mono tracking-wide uppercase">{label}</span>}
        </span>
    );
}

export function EmptyState({ title, description, action, icon }: { title: string; description?: ReactNode; action?: ReactNode; icon?: ReactNode }) {
    return (
        <div className="flex flex-col items-center justify-center rounded-lg border border-dashed px-6 py-14 text-center">
            <div className="mb-4 text-muted-foreground/70">{icon ?? <Inbox className="size-8" strokeWidth={1.25} />}</div>
            <p className="font-display text-2xl">{title}</p>
            {description && <p className="mt-2 max-w-md text-sm text-muted-foreground">{description}</p>}
            {action && <div className="mt-5">{action}</div>}
        </div>
    );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
    const message = error instanceof Error ? error.message : 'Something went wrong.';
    return (
        <div className="flex items-start gap-3 rounded-lg border border-destructive/30 bg-destructive/5 p-4 text-sm">
            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-destructive" />
            <div className="flex-1">
                <p className="text-destructive">{message}</p>
                {onRetry && (
                    <Button variant="link" size="sm" className="h-auto p-0 text-xs" onClick={onRetry}>
                        Try again
                    </Button>
                )}
            </div>
        </div>
    );
}

export function Loading({ label = 'Loading…' }: { label?: string }) {
    return (
        <div className="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 className="size-4 animate-spin" /> {label}
        </div>
    );
}

export function FieldError({ error, name }: { error: unknown; name: string }) {
    if (!(error instanceof ApiError)) return null;
    const msg = error.field(name);
    return msg ? <p className="mt-1 text-xs text-destructive">{msg}</p> : null;
}

export function Field({ label, htmlFor, hint, children, error, name }: { label: string; htmlFor?: string; hint?: ReactNode; children: ReactNode; error?: unknown; name?: string }) {
    return (
        <div className="space-y-1.5">
            <Label htmlFor={htmlFor} className="text-xs font-medium tracking-wide text-muted-foreground">
                {label}
            </Label>
            {children}
            {hint && <p className="text-xs text-muted-foreground/80">{hint}</p>}
            {name && <FieldError error={error} name={name} />}
        </div>
    );
}

export function CopyField({ value, secret = false, className }: { value: string; secret?: boolean; className?: string }) {
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        } catch {
            /* clipboard unavailable */
        }
    };
    return (
        <div className={cn('flex items-stretch overflow-hidden rounded-md border bg-muted/50', className)}>
            <code dir="ltr" className={cn('min-w-0 flex-1 overflow-x-auto px-3 py-2 font-mono text-xs whitespace-nowrap', secret && 'text-primary')}>
                {value}
            </code>
            <button type="button" onClick={copy} className="border-s px-3 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground" aria-label="Copy">
                {copied ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
            </button>
        </div>
    );
}

export function ConfirmDialog({
    open,
    onOpenChange,
    title,
    description,
    confirmLabel = 'Confirm',
    destructive = false,
    pending = false,
    onConfirm,
    children,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    title: string;
    description?: ReactNode;
    confirmLabel?: string;
    destructive?: boolean;
    pending?: boolean;
    onConfirm: () => void;
    children?: ReactNode;
}) {
    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle className="font-display text-2xl font-normal">{title}</AlertDialogTitle>
                    {description && <AlertDialogDescription asChild><div>{description}</div></AlertDialogDescription>}
                </AlertDialogHeader>
                {children}
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={pending}>Cancel</AlertDialogCancel>
                    <AlertDialogAction
                        disabled={pending}
                        onClick={(e) => {
                            e.preventDefault();
                            onConfirm();
                        }}
                        className={cn(destructive && 'bg-destructive text-white hover:bg-destructive/90')}
                    >
                        {pending && <Loader2 className="size-4 animate-spin" />}
                        {confirmLabel}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function Pager({ page, lastPage, onPage }: { page: number; lastPage: number; onPage: (p: number) => void }) {
    if (lastPage <= 1) return null;
    return (
        <div className="flex items-center justify-end gap-2 pt-4 text-xs text-muted-foreground">
            <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => onPage(page - 1)}>
                Previous
            </Button>
            <span className="font-mono">
                {page} / {lastPage}
            </span>
            <Button variant="outline" size="sm" disabled={page >= lastPage} onClick={() => onPage(page + 1)}>
                Next
            </Button>
        </div>
    );
}

export function KeyValue({ label, children, mono = false }: { label: string; children: ReactNode; mono?: boolean }) {
    return (
        <div className="grid grid-cols-[minmax(7rem,30%)_1fr] gap-3 border-b border-dashed py-2 text-sm last:border-0">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className={cn('min-w-0 break-words', mono && 'font-mono text-xs')}>{children}</dd>
        </div>
    );
}

export function SectionTitle({ children, aside }: { children: ReactNode; aside?: ReactNode }) {
    return (
        <div className="mb-3 flex items-center justify-between gap-3">
            <h2 className="font-mono text-[11px] tracking-[0.18em] text-muted-foreground uppercase">{children}</h2>
            {aside}
        </div>
    );
}
