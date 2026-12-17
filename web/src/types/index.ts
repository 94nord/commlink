import { LucideIcon } from 'lucide-react';

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** Views listed under the item, e.g. the inbox's Afventer / Åben / Arkiveret. */
    children?: NavChild[];
}

export interface NavChild {
    title: string;
    url: string;
    isActive: boolean;
    /** Shown beside the title; omitted where a number says nothing. */
    count?: number;
    /** A control rather than a place, e.g. "Show more": rendered as a button. */
    onSelect?: () => void;
}

/** A part of the product a firm is switched on for (server: App\Enums\Module). */
export type Module = 'sms' | 'email' | 'invitations';

export interface User {
    id: number;
    corporation_id: number;
    name: string;
    email: string;
    avatar?: string;
    is_admin: boolean;
    /** The modules the user's corporation is switched on for. */
    modules: Module[];
    /** The firm's footer under outgoing email (sanitized HTML), if it has one. */
    email_footer_html: string | null;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}
