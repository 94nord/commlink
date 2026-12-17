import { Input } from '@/components/ui/input';
import type { InboxFilters } from '@/pages/inbox/filters';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router-dom';

/**
 * Above the inbox list: search, on the server — name, any address, case
 * number, message text. Tags, channel and sag are left to the URL for now,
 * and saved visninger are put away until they are rethought
 * (docs/todo.md).
 */
export default function FilterBar({ filters }: { filters: InboxFilters }) {
    const { t } = useTranslation('inbox');
    const [searchParams, setSearchParams] = useSearchParams();

    // Typed locally, sent once typing pauses: every keystroke a request
    // would be wasted, and the URL would fill the history with fragments.
    const [search, setSearch] = useState(filters.q ?? '');
    useEffect(() => setSearch(filters.q ?? ''), [filters.q]);
    useEffect(() => {
        if (search.trim() === (filters.q ?? '')) return;
        const timer = window.setTimeout(() => {
            const query = new URLSearchParams(searchParams);
            if (search.trim() === '') query.delete('q');
            else query.set('q', search.trim());
            setSearchParams(query, { replace: true });
        }, 300);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    return (
        <div className="border-b p-2">
            <Input
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('search_placeholder')}
                aria-label={t('search_placeholder')}
            />
        </div>
    );
}
