import { api } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useInboxViews, viewHref } from '@/pages/inbox/filters';
import { POLL_MS } from '@/pages/inbox/shared';
import { type NavItem } from '@/types';
import { useQuery } from '@tanstack/react-query';
import { Building2, CalendarCheck, ChevronLeft, ChevronRight, FolderOpen, Inbox, UserCog, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import AppLogo from './app-logo';

export function AppSidebar() {
    const { user } = useAuth();
    const { t } = useTranslation(['nav', 'common']);
    const { state, toggleSidebar } = useSidebar();
    const location = useLocation();
    const [searchParams] = useSearchParams();

    // The inbox's built-in views (docs/cases-plan.md, decision 23), under
    // Indbakke rather than as tabs above the list. Their URLs are the ones
    // the tabs had, so old links still land in the right place.
    const { data: counts } = useQuery({
        // Under the `conversations` prefix, so everything that refreshes the
        // inbox — the socket, a send, archiving — refreshes these too.
        queryKey: ['conversations', 'counts'],
        queryFn: () => api.get<{ awaiting: number; open: number; views: Record<string, number | null> }>('/api/conversations/counts'),
        refetchInterval: POLL_MS,
        enabled: !!user,
    });
    const inBroadcasts = location.pathname === '/inbox/broadcasts' || location.pathname.startsWith('/inbox/broadcasts/');
    const inInbox = !inBroadcasts && (location.pathname === '/inbox' || location.pathname.startsWith('/inbox/'));
    const inboxView = searchParams.get('view');

    // The firm's own visninger, after the built-in ones; past ten, the rest
    // wait behind "Show more" so the sidebar stays a sidebar.
    const { data: viewsData } = useInboxViews();
    const savedViews = viewsData?.views ?? [];
    const [allViews, setAllViews] = useState(false);
    const shownViews = allViews ? savedViews : savedViews.slice(0, 10);

    const baseNavItems: NavItem[] = [
        {
            title: t('inbox'),
            url: '/inbox',
            icon: Inbox,
            children: [
                {
                    title: t('inbox_awaiting'),
                    url: '/inbox',
                    isActive: inInbox && inboxView !== 'open' && inboxView !== 'archived',
                    count: counts?.awaiting,
                },
                { title: t('inbox_open'), url: '/inbox?view=open', isActive: inInbox && inboxView === 'open', count: counts?.open },
                { title: t('inbox_archived'), url: '/inbox?view=archived', isActive: inInbox && inboxView === 'archived' },
                ...shownViews.map((view) => ({
                    title: view.name,
                    url: viewHref(view),
                    isActive: inInbox && inboxView === `v${view.id}`,
                    count: counts?.views?.[view.id] ?? undefined,
                })),
                ...(savedViews.length > 10
                    ? [
                          {
                              title: allViews ? t('inbox_views_fewer') : t('inbox_views_more', { count: savedViews.length - 10 }),
                              url: '#more-views',
                              isActive: false,
                              onSelect: () => setAllViews((value) => !value),
                          },
                      ]
                    : []),
                { title: t('inbox_broadcasts'), url: '/inbox/broadcasts', isActive: inBroadcasts },
            ],
        },
        {
            title: t('cases'),
            url: '/cases',
            icon: FolderOpen,
        },
        // Behind the invitations module; the API refuses it without one too.
        ...(user?.modules.includes('invitations')
            ? [
                  {
                      title: t('invitations'),
                      url: '/invitations',
                      icon: CalendarCheck,
                  },
              ]
            : []),
        {
            title: t('customers'),
            url: '/customers',
            icon: Users,
        },
    ];

    // Admin-only: managing staff and corporation settings.
    const adminNavItems: NavItem[] = [
        {
            title: t('staff'),
            url: '/staff',
            icon: UserCog,
        },
        {
            title: t('corporation'),
            url: '/corporation',
            icon: Building2,
        },
    ];

    const mainNavItems = user?.is_admin ? [...baseNavItems, ...adminNavItems] : baseNavItems;

    return (
        <Sidebar collapsible="icon" variant="inset">
            {/* The menu button is a small round one on the seam between the
                menu and the page, level with the logo — it takes no row of
                its own anywhere, and sits in the same place open or folded.
                Wide screens only: on a phone the menu is a sheet, opened from
                the bar in AppSidebarHeader. */}
            <button
                type="button"
                onClick={toggleSidebar}
                aria-label={t('common:sr_toggle_sidebar')}
                title={t('common:sr_toggle_sidebar')}
                className="bg-background text-muted-foreground hover:text-foreground focus-visible:ring-ring absolute top-7 -right-2.5 z-20 hidden size-6 items-center justify-center rounded-full border shadow-sm transition-colors focus-visible:ring-2 focus-visible:outline-hidden md:flex"
            >
                {state === 'expanded' ? <ChevronLeft className="size-3.5" /> : <ChevronRight className="size-3.5" />}
            </button>

            <SidebarHeader>
                <SidebarMenu>
                    {/* Folded, the lg button shrinks from h-12 to size-8; a fixed
                        h-12 row keeps it centred where it was, so the logo stays
                        level with the round menu button above. */}
                    <SidebarMenuItem className="flex h-12 items-center">
                        <SidebarMenuButton size="lg" asChild>
                            <Link to="/inbox">
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
