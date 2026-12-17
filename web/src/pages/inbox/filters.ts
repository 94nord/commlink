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

/**
 * The list as the URL describes it. `view` is the built-in view (`open`,
 * `archived`, bare for Afventer); everything else — tags, channel, sag,
 * search — is read from the URL itself. Saved visninger are put away for
 * now (docs/todo.md); a link to one (`?view=v12`) opens Afventer.
 */
export function readFilters(params: URLSearchParams): { key: string; filters: InboxFilters } {
    const viewParam = params.get('view');
    const status: InboxFilters['status'] = viewParam === 'open' || viewParam === 'archived' ? viewParam : 'awaiting';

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
    if (filters.status === 'awaiting') params.set('awaiting', 'us');
    if (filters.status === 'archived') params.set('status', 'archived');
    filters.tags.forEach((id) => params.append('tag[]', String(id)));
    if (filters.channel) params.set('channel', filters.channel);
    if (filters.case) params.set('case', filters.case);
    if (filters.q) params.set('q', filters.q);
    const query = params.toString();
    return query === '' ? '' : `?${query}`;
}
