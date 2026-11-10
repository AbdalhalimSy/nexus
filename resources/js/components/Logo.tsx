import { cn } from '@/lib/utils';

/** SAYA Nexus mark: two interlocking rings (mail and agents). Inherits colour via currentColor. */
export function LogoMark({ className, title }: { className?: string; title?: string }) {
    return (
        <svg
            viewBox="0 0 64 64"
            fill="none"
            stroke="currentColor"
            strokeWidth={4}
            className={cn('shrink-0', className)}
            role={title ? 'img' : undefined}
            aria-hidden={title ? undefined : true}
            aria-label={title}
        >
            <path d="M26.78 47.76A16 16 0 1 1 36.26 42.28" />
            <path d="M37.22 16.24A16 16 0 1 1 27.74 21.72" />
        </svg>
    );
}
