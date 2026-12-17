import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router-dom';

export function NavMain({ items = [] }: { items: NavItem[] }) {
    const location = useLocation();
    const { t } = useTranslation('nav');
    const { state, isMobile } = useSidebar();
    // Folded to icons there is no room for sub-items, so an item with views
    // opens a small menu of them instead of navigating straight away.
    const folded = state === 'collapsed' && !isMobile;

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>{t('platform')}</SidebarGroupLabel>
            <SidebarMenu>
                {items.map((item) => {
                    // Stay lit on child routes too, e.g. /inbox/12.
                    const isActive = item.url === location.pathname || location.pathname.startsWith(`${item.url}/`);

                    if (item.children && folded) {
                        return (
                            <SidebarMenuItem key={item.title}>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <SidebarMenuButton isActive={isActive} tooltip={item.title}>
                                            {item.icon && <item.icon />}
                                            <span>{item.title}</span>
                                        </SidebarMenuButton>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent side="right" align="start">
                                        <DropdownMenuLabel>{item.title}</DropdownMenuLabel>
                                        {item.children
                                            .filter((child) => !child.onSelect)
                                            .map((child) => (
                                                <DropdownMenuItem key={child.url} asChild>
                                                    <Link to={child.url} className="flex justify-between gap-4">
                                                        <span>{child.title}</span>
                                                        {child.count !== undefined && (
                                                            <span className="text-muted-foreground tabular-nums">{child.count}</span>
                                                        )}
                                                    </Link>
                                                </DropdownMenuItem>
                                            ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </SidebarMenuItem>
                        );
                    }

                    return (
                        <SidebarMenuItem key={item.title}>
                            <SidebarMenuButton asChild isActive={isActive && !item.children}>
                                <Link to={item.url}>
                                    {item.icon && <item.icon />}
                                    <span>{item.title}</span>
                                </Link>
                            </SidebarMenuButton>
                            {item.children && (
                                <SidebarMenuSub aria-label={t('inbox_views')}>
                                    {item.children.map((child) => (
                                        <SidebarMenuSubItem key={child.url}>
                                            {child.onSelect ? (
                                                <SidebarMenuSubButton asChild>
                                                    <button type="button" className="text-muted-foreground w-full" onClick={child.onSelect}>
                                                        <span>{child.title}</span>
                                                    </button>
                                                </SidebarMenuSubButton>
                                            ) : (
                                                <SidebarMenuSubButton asChild isActive={child.isActive}>
                                                    <Link to={child.url} aria-current={child.isActive ? 'page' : undefined}>
                                                        <span>{child.title}</span>
                                                        {child.count !== undefined && child.count > 0 && (
                                                            <span className="ml-auto text-xs tabular-nums">{child.count}</span>
                                                        )}
                                                    </Link>
                                                </SidebarMenuSubButton>
                                            )}
                                        </SidebarMenuSubItem>
                                    ))}
                                </SidebarMenuSub>
                            )}
                        </SidebarMenuItem>
                    );
                })}
            </SidebarMenu>
        </SidebarGroup>
    );
}
