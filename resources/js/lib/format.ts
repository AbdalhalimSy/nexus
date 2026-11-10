import type { MailAddress } from './types';

let currentLocale = 'en';
export function setFormatLocale(locale: string) {
    currentLocale = locale;
}

export function formatDate(iso: string | null | undefined, opts: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' }): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '—';
    return new Intl.DateTimeFormat(currentLocale, opts).format(d);
}

export function relativeTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso).getTime();
    if (Number.isNaN(d)) return '—';
    const diff = (d - Date.now()) / 1000;
    const rtf = new Intl.RelativeTimeFormat(currentLocale, { numeric: 'auto' });
    const abs = Math.abs(diff);
    if (abs < 60) return rtf.format(Math.round(diff), 'second');
    if (abs < 3600) return rtf.format(Math.round(diff / 60), 'minute');
    if (abs < 86400) return rtf.format(Math.round(diff / 3600), 'hour');
    if (abs < 86400 * 30) return rtf.format(Math.round(diff / 86400), 'day');
    return formatDate(iso, { dateStyle: 'medium' });
}

export function shortDate(iso: string | null | undefined): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const now = new Date();
    if (d.toDateString() === now.toDateString()) {
        return new Intl.DateTimeFormat(currentLocale, { timeStyle: 'short' }).format(d);
    }
    if (d.getFullYear() === now.getFullYear()) {
        return new Intl.DateTimeFormat(currentLocale, { month: 'short', day: 'numeric' }).format(d);
    }
    return new Intl.DateTimeFormat(currentLocale, { dateStyle: 'medium' }).format(d);
}

export function bytes(n: number | null | undefined): string {
    if (n === null || n === undefined) return '—';
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

export function addr(a: MailAddress | null | undefined): string {
    if (!a) return '—';
    return a.name ? `${a.name} <${a.email}>` : a.email;
}

export function addrShort(a: MailAddress | null | undefined): string {
    if (!a) return '(unknown sender)';
    return a.name || a.email;
}

export function addrList(list: MailAddress[] | null | undefined): string {
    return (list ?? []).map(addr).join(', ');
}

export function humanize(s: string): string {
    return s.replace(/^can_/, '').replace(/_/g, ' ');
}
