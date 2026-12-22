import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { type BreadcrumbItem } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
    fullHeight = false,
}: {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    fullHeight?: boolean;
}) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" fullHeight={fullHeight}>
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                {/* Wide screens: the way back up, on pages below another one.
                    A top-level page's only crumb would repeat its heading. */}
                {breadcrumbs.length > 1 && (
                    <div className="hidden shrink-0 px-4 pt-4 md:block">
                        <Breadcrumbs breadcrumbs={breadcrumbs} />
                    </div>
                )}
                {children}
            </AppContent>
        </AppShell>
    );
}
