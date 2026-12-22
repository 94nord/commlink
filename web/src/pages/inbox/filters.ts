/**
 * What narrows the inbox list — the client's mirror of
 * App\Inbox\ConversationFilters (docs/cases-plan.md, slice 6).
 */
export interface InboxFilters {
    status: 'open' | 'archived';
    tags: number[];
    channel: string | null;
    case: 'has' | 'none' | null;
    q: string | null;
}

/**
 * The list as the URL describes it. `view` is the built-in view
 * (`archived`, bare for Åbne); everything else — tags, channel, sag, search
 * — is read from the URL itself. Any other `view` opens Åbne: an old
 * `?view=open` link, or one to a saved visning (`?view=v12`), which are put
 * away for now (docs/todo.md).
 */
export function readFilters(params: URLSearchParams): { key: string; filters: InboxFilters } {
    const status: InboxFilters['status'] = params.get('view') === 'archived' ? 'archived' : 'open';

    const caseParam = params.get('case');

    return {
        key: status,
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

/** The list's API query for a filter set. */
export function apiQuery(filters: InboxFilters): string {
    const params = new URLSearchParams();
    if (filters.status === 'archived') params.set('status', 'archived');
    filters.tags.forEach((id) => params.append('tag[]', String(id)));
    if (filters.channel) params.set('channel', filters.channel);
    if (filters.case) params.set('case', filters.case);
    if (filters.q) params.set('q', filters.q);
    const query = params.toString();
    return query === '' ? '' : `?${query}`;
}
