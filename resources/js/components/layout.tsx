import { useState } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    Bot,
    CheckCheck,
    Inbox,
    KeyRound,
    LayoutDashboard,
    Languages,
    LogOut,
    Mail,
    Menu,
    Monitor,
    Moon,
    ScrollText,
    Settings,
    Sun,
} from 'lucide-react';
import { LogoMark } from '@/components/Logo';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { LOCALES, useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/utils';

const NAV = [
    { to: '/', label: 'Overview', icon: LayoutDashboard, end: true },
    { to: '/accounts', label: 'Email accounts', icon: Mail },
    { to: '/explorer', label: 'Email explorer', icon: Inbox },
    { to: '/agents', label: 'Connected agents', icon: Bot },
    { to: '/permissions', label: 'Permissions', icon: KeyRound },
    { to: '/approvals', label: 'Approvals', icon: CheckCheck, badge: true },
    { to: '/audit', label: 'Audit logs', icon: ScrollText },
    { to: '/settings', label: 'Settings', icon: Settings },
];

function Brand() {
    const { t } = useI18n();
    return (
        <div className="px-5 pt-6 pb-8">
            <div className="flex items-center gap-3">
                <LogoMark className="size-9 text-primary" />
                <div className="leading-tight">
                    <p className="font-display text-xl">SAYA Nexus</p>
                    <p className="font-mono text-[10px] tracking-[0.16em] text-muted-foreground uppercase">{t('Personal AI Connectivity Hub')}</p>
                </div>
            </div>
        </div>
    );
}

function NavItems({ onNavigate }: { onNavigate?: () => void }) {
    const { t } = useI18n();
    const pending = useQuery({
        queryKey: ['overview'],
        queryFn: () => api.get<{ stats: { approvals_pending: number; sends_uncertain: number } }>('overview'),
        staleTime: 30_000,
        refetchInterval: 60_000,
    });
    const count = (pending.data?.stats.approvals_pending ?? 0) + (pending.data?.stats.sends_uncertain ?? 0);

    return (
        <nav className="flex flex-col gap-0.5 px-3">
            {NAV.map(({ to, label, icon: Icon, end, badge }) => (
                <NavLink
                    key={to}
                    to={to}
                    end={end}
                    onClick={onNavigate}
                    className={({ isActive }) =>
                        cn(
                            'group relative flex items-center gap-3 rounded-md px-3 py-2 text-sm transition-colors',
                            isActive ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent/60 hover:text-foreground',
                        )
                    }
                >
                    {({ isActive }) => (
                        <>
                            {isActive && <span className="absolute inset-y-2 start-0 w-0.5 rounded-full bg-primary" />}
                            <Icon className={cn('size-4', isActive && 'text-primary')} strokeWidth={1.75} />
                            <span className="flex-1">{t(label)}</span>
                            {badge && count > 0 && <span className="rounded-full bg-primary px-1.5 py-px font-mono text-[10px] text-primary-foreground">{count}</span>}
                        </>
                    )}
                </NavLink>
            ))}
        </nav>
    );
}

function UserMenu() {
    const { me } = useAuth();
    const { theme, setTheme } = useTheme();
    const { t, locale, setLocale } = useI18n();
    const qc = useQueryClient();
    const navigate = useNavigate();
    const logout = useMutation({
        mutationFn: () => api.post('auth/logout'),
        onSettled: async () => {
            qc.clear();
            await qc.invalidateQueries({ queryKey: ['me'] });
            navigate('/login', { replace: true });
        },
    });

    const themes = [
        { key: 'light' as const, label: 'Light', icon: Sun },
        { key: 'dark' as const, label: 'Dark', icon: Moon },
        { key: 'system' as const, label: 'System', icon: Monitor },
    ];

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button className="flex w-full items-center gap-3 rounded-md px-3 py-2 text-start transition-colors hover:bg-accent/60">
                    <div className="grid size-8 place-items-center rounded-full border bg-card font-mono text-xs uppercase">{me?.user?.name?.slice(0, 2)}</div>
                    <div className="min-w-0 flex-1 leading-tight">
                        <p className="truncate text-sm">{me?.user?.name}</p>
                        <p className="truncate text-xs text-muted-foreground">{me?.user?.email}</p>
                    </div>
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="top" className="w-60">
                <DropdownMenuLabel className="font-mono text-[10px] tracking-widest text-muted-foreground uppercase">{t('Theme')}</DropdownMenuLabel>
                {themes.map(({ key, label, icon: Icon }) => (
                    <DropdownMenuItem key={key} onClick={() => setTheme(key)} className={cn(theme === key && 'text-primary')}>
                        <Icon className="size-4" /> {t(label)}
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                <DropdownMenuLabel className="font-mono text-[10px] tracking-widest text-muted-foreground uppercase">
                    <Languages className="me-1 inline size-3" />
                    {t('Language')}
                </DropdownMenuLabel>
                {LOCALES.map((l) => (
                    <DropdownMenuItem key={l.code} onClick={() => setLocale(l.code)} className={cn(locale === l.code && 'text-primary')}>
                        {l.label}
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={() => logout.mutate()} className="text-destructive focus:text-destructive">
                    <LogOut className="size-4" /> {t('Sign out')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function SidebarBody({ onNavigate }: { onNavigate?: () => void }) {
    return (
        <div className="flex h-full flex-col">
            <Brand />
            <div className="flex-1 overflow-y-auto">
                <NavItems onNavigate={onNavigate} />
            </div>
            <div className="border-t p-3">
                <UserMenu />
            </div>
        </div>
    );
}

export function AppLayout() {
    const [open, setOpen] = useState(false);
    const { dir } = useI18n();

    return (
        <div className="grain relative min-h-screen">
            <aside className="fixed inset-y-0 start-0 z-20 hidden w-64 border-e bg-sidebar lg:block">
                <SidebarBody />
            </aside>

            <div className="sticky top-0 z-30 flex items-center gap-3 border-b bg-background/85 px-4 py-3 backdrop-blur lg:hidden">
                <Button variant="ghost" size="icon" onClick={() => setOpen(true)} aria-label="Open navigation">
                    <Menu className="size-5" />
                </Button>
                <LogoMark className="size-6 text-primary" />
                <span className="font-display text-xl">SAYA Nexus</span>
            </div>
            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent side={dir === 'rtl' ? 'right' : 'left'} className="w-72 bg-sidebar p-0">
                    <SheetTitle className="sr-only">Navigation</SheetTitle>
                    <SidebarBody onNavigate={() => setOpen(false)} />
                </SheetContent>
            </Sheet>

            <main className="relative z-10 lg:ps-64">
                <div className="mx-auto max-w-7xl px-4 py-8 md:px-8 md:py-10">
                    <Outlet />
                </div>
            </main>
        </div>
    );
}
