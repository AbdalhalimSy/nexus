import { lazy, Suspense, type ReactNode } from 'react';
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { Toaster } from 'sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { AppLayout } from '@/components/layout';
import { Loading } from '@/components/common';
import { ApiError } from '@/lib/api';
import { AuthProvider, useAuth } from '@/lib/auth';
import { I18nProvider } from '@/lib/i18n';
import { ThemeProvider, useTheme } from '@/lib/theme';
import LoginPage from '@/pages/Login';

const OverviewPage = lazy(() => import('@/pages/Overview'));
const AccountsPage = lazy(() => import('@/pages/Accounts'));
const AccountDetailPage = lazy(() => import('@/pages/AccountDetail'));
const ExplorerPage = lazy(() => import('@/pages/Explorer'));
const AgentsPage = lazy(() => import('@/pages/Agents'));
const AgentDetailPage = lazy(() => import('@/pages/AgentDetail'));
const PermissionsPage = lazy(() => import('@/pages/Permissions'));
const ApprovalsPage = lazy(() => import('@/pages/Approvals'));
const ApprovalDetailPage = lazy(() => import('@/pages/ApprovalDetail'));
const AuditPage = lazy(() => import('@/pages/Audit'));
const SettingsPage = lazy(() => import('@/pages/Settings'));
const ConnectPage = lazy(() => import('@/pages/Connect'));

const queryClient = new QueryClient({
    defaultOptions: {
        queries: {
            retry: (count, error) => !(error instanceof ApiError && error.status < 500) && count < 1,
            refetchOnWindowFocus: false,
        },
    },
});

function RequireAuth({ children }: { children: ReactNode }) {
    const { me, loading } = useAuth();
    const location = useLocation();
    if (loading) return <div className="grid min-h-screen place-items-center"><Loading /></div>;
    if (!me?.authenticated) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />;
    return <>{children}</>;
}

function ThemedToaster() {
    const { theme } = useTheme();
    return <Toaster theme={theme} position="bottom-right" richColors closeButton />;
}

export function App() {
    return (
        <ThemeProvider>
            <I18nProvider>
                <QueryClientProvider client={queryClient}>
                    <TooltipProvider delayDuration={200}>
                        <BrowserRouter>
                            <AuthProvider>
                                <Suspense fallback={<div className="p-10"><Loading /></div>}>
                                    <Routes>
                                        <Route path="/login" element={<LoginPage />} />
                                        <Route path="/connect/:id" element={<RequireAuth><ConnectPage /></RequireAuth>} />
                                        <Route element={<RequireAuth><AppLayout /></RequireAuth>}>
                                            <Route index element={<OverviewPage />} />
                                            <Route path="accounts" element={<AccountsPage />} />
                                            <Route path="accounts/:id" element={<AccountDetailPage />} />
                                            <Route path="explorer" element={<ExplorerPage />} />
                                            <Route path="agents" element={<AgentsPage />} />
                                            <Route path="agents/:id" element={<AgentDetailPage />} />
                                            <Route path="permissions" element={<PermissionsPage />} />
                                            <Route path="approvals" element={<ApprovalsPage />} />
                                            <Route path="approvals/:id" element={<ApprovalDetailPage />} />
                                            <Route path="audit" element={<AuditPage />} />
                                            <Route path="settings" element={<SettingsPage />} />
                                            <Route path="*" element={<Navigate to="/" replace />} />
                                        </Route>
                                    </Routes>
                                </Suspense>
                            </AuthProvider>
                        </BrowserRouter>
                        <ThemedToaster />
                    </TooltipProvider>
                </QueryClientProvider>
            </I18nProvider>
        </ThemeProvider>
    );
}
