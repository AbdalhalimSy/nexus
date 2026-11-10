import { createContext, useContext, useEffect, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, setUnauthenticatedHandler } from './api';
import type { Me } from './types';

const AuthContext = createContext<{ me: Me | undefined; loading: boolean; refresh: () => Promise<unknown> } | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
    const qc = useQueryClient();
    const query = useQuery({ queryKey: ['me'], queryFn: () => api.get<Me>('auth/me'), staleTime: 60_000, retry: false });

    useEffect(() => {
        setUnauthenticatedHandler(() => {
            qc.clear();
            qc.invalidateQueries({ queryKey: ['me'] });
        });
    }, [qc]);

    return <AuthContext.Provider value={{ me: query.data, loading: query.isLoading, refresh: query.refetch }}>{children}</AuthContext.Provider>;
}

export function useAuth() {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth outside provider');
    return ctx;
}
