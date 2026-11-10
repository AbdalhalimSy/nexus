import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { setFormatLocale } from './format';
import ar from './locales/ar';

/**
 * Gettext-style i18n: the English source string is the key (like Laravel JSON translations).
 * Missing translations fall back to English, so adding a locale is just adding a dictionary.
 * `{name}` placeholders are interpolated.
 */
export type Locale = 'en' | 'ar';

const dictionaries: Record<Locale, Record<string, string>> = { en: {}, ar };
const RTL: Locale[] = ['ar'];

export const LOCALES: { code: Locale; label: string }[] = [
    { code: 'en', label: 'English' },
    { code: 'ar', label: 'العربية (preview)' },
];

interface I18nValue {
    locale: Locale;
    dir: 'ltr' | 'rtl';
    setLocale: (l: Locale) => void;
    t: (key: string, vars?: Record<string, string | number>) => string;
}

const I18nContext = createContext<I18nValue | null>(null);

function initialLocale(): Locale {
    try {
        const stored = localStorage.getItem('nexus.locale');
        if (stored === 'ar' || stored === 'en') return stored;
    } catch {
        /* storage unavailable */
    }
    return 'en';
}

export function I18nProvider({ children }: { children: ReactNode }) {
    const [locale, setLocaleState] = useState<Locale>(initialLocale);
    const dir = RTL.includes(locale) ? 'rtl' : 'ltr';

    useEffect(() => {
        document.documentElement.lang = locale;
        document.documentElement.dir = dir;
        setFormatLocale(locale === 'ar' ? 'ar' : 'en');
    }, [locale, dir]);

    const setLocale = useCallback((l: Locale) => {
        try {
            localStorage.setItem('nexus.locale', l);
        } catch {
            /* ignore */
        }
        setLocaleState(l);
    }, []);

    const t = useCallback(
        (key: string, vars?: Record<string, string | number>) => {
            let s = dictionaries[locale][key] ?? key;
            if (vars) for (const [k, v] of Object.entries(vars)) s = s.replaceAll(`{${k}}`, String(v));
            return s;
        },
        [locale],
    );

    const value = useMemo(() => ({ locale, dir: dir as 'ltr' | 'rtl', setLocale, t }), [locale, dir, setLocale, t]);
    return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>;
}

export function useI18n() {
    const ctx = useContext(I18nContext);
    if (!ctx) throw new Error('useI18n outside provider');
    return ctx;
}
