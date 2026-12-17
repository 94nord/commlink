import type { ColumnDef } from '@tanstack/react-table';

export type ColumnMeta = {
    /** The column can be sorted; its id is the sort key sent to the server. */
    sortable?: boolean;
    /** Classes for the column's header and cells, e.g. width or alignment. */
    className?: string;
    /** The headline of a row's card on phones; the first column if none is marked. */
    cardTitle?: boolean;
};

export type DataTableColumn<T> = ColumnDef<T, unknown> & {
    id: string;
    header: string;
    meta?: ColumnMeta;
};

export type Sort = { sort: string; dir: 'asc' | 'desc' };

/**
 * One page of a list, as `App\Support\TableQuery::page()` sends it.
 * `counts` carries how many rows each of the list's views holds.
 */
export type Paginated<T> = {
    data: T[];
    currentPage: number;
    lastPage: number;
    total: number;
    /** 1-based index of the first and last row on this page; null when empty. */
    from: number | null;
    to: number | null;
    counts?: Record<string, number>;
};

/**
 * Fixed views above the list, kept in the URL under `param`; the first
 * option is the default and leaves the URL clean. Counts come from the
 * server's `counts`.
 */
export type Views = { param: string; options: { value: string; label: string }[] };
