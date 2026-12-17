import { api } from '@/api/client';
import { useQuery } from '@tanstack/react-query';

/**
 * What narrows the inbox list — the client's mirror of
 * App\Inbox\ConversationFilters (docs/cases-plan.md, slice 6).
 */
export interface InboxFilters {
    status: 'awaiting' | 'open' | 'archived';
    tags: number[];
    channel: string | null;
    case: 'has' | 'none' | null;
    q: string | null;
}

/** A visning: saved filters the whole firm shares. */
export interface InboxView {
    id: number;
    name: string;
    filters: InboxFilters;
    position: number;
}

export function useInboxViews() {
    return useQuery({
        queryKey: ['inbox-views'],
        queryFn: () => api.get<{ views: InboxView[] }>('/api/inbox-views'),
    });
}

/**
 * The list as the URL describes it. `view` is the built-in view (`open`,
 * `archived`, bare for Afventer) or a visning (`v12`), which supplies the
 * status; everything else — tags, channel, sag, search — is read from the
 * URL itself, so a visning opened from the sidebar arrives with its filters
 * spelled out, and changing one is just editing the URL.
 */
export function readFilters(params: URLSearchParams, views: InboxView[]): { key: string; view: InboxView | null; filters: InboxFilters } {
    const viewParam = params.get('view');
    const match = viewParam?.match(/^v(\d+)$/);
    const view = match ? (views.find((item) => item.id === Number(match[1])) ?? null) : null;

    const status: InboxFilters['status'] = view
        ? view.filters.status
        : viewParam === 'open' || viewParam === 'archived'
          ? viewParam
          : // A visning not loaded yet: open, until it is.
            match
            ? 'open'
            : 'awaiting';

    const caseParam = params.get('case');

    return {
        key: match ? `v${match[1]}` : status,
        view,
        filters: {
            status,
            tags: params.getAll('tag').map(Number).filter(Number.isInteger),
            channel: params.get('channel') || null,
            case: caseParam === 'has' || caseParam === 'none' ? caseParam : null,
            q: params.get('q')?.trim() || null,
        },
    };
}

/** True when anything beyond the built-in view narrows the list. */
export function hasFilters(filters: InboxFilters): boolean {
    return filters.tags.length > 0 || filters.channel !== null || filters.case !== null || filters.q !== null;
}

export function sameFilters(a: InboxFilters, b: InboxFilters): boolean {
    const tags = (f: InboxFilters) => [...f.tags].sort((x, y) => x - y).join(',');

    return a.status === b.status && tags(a) === tags(b) && a.channel === b.channel && a.case === b.case && (a.q ?? null) === (b.q ?? null);
}

/** The filter part of the URL, without the view. */
export function filterParams(filters: InboxFilters): URLSearchParams {
    const params = new URLSearchParams();
    filters.tags.forEach((id) => params.append('tag', String(id)));
    if (filters.channel) params.set('channel', filters.channel);
    if (filters.case) params.set('case', filters.case);
    if (filters.q) params.set('q', filters.q);
    return params;
}

/** Where a visning lives: its id, and its filters spelled out. */
export function viewHref(view: InboxView): string {
    const params = filterParams(view.filters);
    params.set('view', `v${view.id}`);
    return `/inbox?${params}`;
}

/** The list's API query for a filter set. */
export function apiQuery(filters: InboxFilters): string {
    const params = new URLSearchParams();
    if (filters.status === 'awaiting') params.set('awaiting', 'us');
    if (filters.status === 'archived') params.set('status', 'archived');
    filters.tags.forEach((id) => params.append('tag[]', String(id)));
    if (filters.channel) params.set('channel', filters.channel);
    if (filters.case) params.set('case', filters.case);
    if (filters.q) params.set('q', filters.q);
    const query = params.toString();
    return query === '' ? '' : `?${query}`;
}
