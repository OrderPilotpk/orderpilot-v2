import React from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { Toaster } from 'sonner';
import { retryDelay, shouldRetryQuery } from '../lib/queryPolicy';

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      refetchOnWindowFocus: false,
      refetchOnReconnect: false,
      refetchIntervalInBackground: false,
      staleTime: 1000 * 60 * 5, // 5 minutes
      retry: shouldRetryQuery,
      retryDelay,
    },
    mutations: { retry: false },
  },
});

export function Providers({ children }: { children: React.ReactNode }) {
  return (
    <QueryClientProvider client={queryClient}>
      {children}
      <Toaster position="bottom-right" expand={true} richColors theme="light" closeButton />
    </QueryClientProvider>
  );
}
