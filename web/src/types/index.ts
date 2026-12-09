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
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}
