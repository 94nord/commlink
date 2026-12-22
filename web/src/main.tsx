import { initializeTheme } from '@/hooks/use-appearance';
import i18n from '@/i18n';
import '@/index.css';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { I18nextProvider } from 'react-i18next';
import { createBrowserRouter, RouterProvider } from 'react-router-dom';
import { App } from './App';

initializeTheme();

const queryClient = new QueryClient();

// A data router only so a page can hold a navigation back (`useBlocker`)
// while it has unsaved work; the routes themselves are still in <App>.
const router = createBrowserRouter([{ path: '*', element: <App /> }]);

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <I18nextProvider i18n={i18n}>
            <QueryClientProvider client={queryClient}>
                <RouterProvider router={router} />
            </QueryClientProvider>
        </I18nextProvider>
    </StrictMode>,
);
