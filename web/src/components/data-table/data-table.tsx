import { api } from '@/api/client';
import Pager from '@/components/data-table/pager';
import type { DataTableColumn, Paginated, Sort, Views } from '@/components/data-table/types';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { flexRender, getCoreRowModel, useReactTable } from '@tanstack/react-table';
import { ArrowDown, ArrowUp, ArrowUpDown, SlidersHorizontal } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';

type Props<T extends { id: number }> = {
    /** The query key's first part — what a mutation invalidates, e.g. 'customers'. */
    queryKey: string;
    /** The list endpoint; the table adds `page`, `sort`, `dir` and `q`. */
    endpoint: string;
    /** Query parameters of the list's own filters, e.g. `&tag[]=3`. */
    params?: string;
    columns: DataTableColumn<T>[];
    defaultSort: Sort;
    searchPlaceholder?: string;
    /** Shown when the list holds nothing at all, filtered or not. */
    emptyText: string;
    /** Where a row leads; without it rows are not links (e.g. personale). */
    rowHref?: (row: T) => string;
    views?: Views;
    /** Filters and actions beside the search box; behind "Filtre" on phones. */
    toolbar?: ReactNode;
    /** What to do with the ticked rows, in the toolbar's row — on phones too. */
    bulkActions?: ReactNode;
    /** A line under the toolbar, e.g. the tags a list is filtered on. */
    toolbarBelow?: ReactNode;
    /** Tick boxes on every row, for bulk actions on what is ticked. */
    selection?: { selected: number[]; onChange: (ids: number[]) => void; label: (row: T) => string };
    /** A compact row for phones; without it a row is a labelled card. */
    mobileRow?: (row: T) => ReactNode;
};

/**
 * The one table the lists use, taken over from glad-lead-system. Sorting,
 * search and paging happen on the server (`App\Support\TableQuery`) and live
 * in the URL, so a link or Back finds the list as it was left. Below `md`
 * the rows become cards or compact rows, with sorting and the toolbar
 * behind one "Filtre" button, so nothing scrolls sideways.
 */
export default function DataTable<T extends { id: number }>({
    queryKey,
    endpoint,
    params = '',
    columns,
    defaultSort,
    searchPlaceholder,
    emptyText,
    rowHref,
    views,
    toolbar,
    toolbarBelow,
    bulkActions,
    selection,
    mobileRow,
}: Props<T>) {
    const { t } = useTranslation('common');
    const navigate = useNavigate();
    const isMobile = useIsMobile();
    const [searchParams, setSearchParams] = useSearchParams();
    const [filtersOpen, setFiltersOpen] = useState(false);

    const sort: Sort = {
        sort: searchParams.get('sort') ?? defaultSort.sort,
        dir: (searchParams.get('dir') as Sort['dir'] | null) ?? (searchParams.get('sort') ? 'asc' : defaultSort.dir),
    };
    const pageNumber = Math.max(1, Number(searchParams.get('page')) || 1);
    const view = views ? (searchParams.get(views.param) ?? views.options[0].value) : undefined;

    /** Writes to the URL; anything but a page move starts on page 1 again. */
    function update(next: Record<string, string | null>) {
        setSearchParams(
            (current) => {
                const query = new URLSearchParams(current);
                if (!('page' in next)) query.delete('page');
                for (const [key, value] of Object.entries(next)) {
                    if (value === null || value === '') query.delete(key);
                    else query.set(key, value);
                }
                return query;
            },
            { replace: true },
        );
    }

    // The search box writes to the URL once typing pauses.
    const [search, setSearch] = useState(searchParams.get('q') ?? '');
    const debouncedSearch = useDebouncedValue(search.trim(), 300);
    useEffect(() => {
        if (debouncedSearch !== (searchParams.get('q') ?? '')) update({ q: debouncedSearch });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [debouncedSearch]);

    const query = new URLSearchParams({ page: String(pageNumber), sort: sort.sort, dir: sort.dir });
    if (searchParams.get('q')) query.set('q', searchParams.get('q')!);
    if (views && view) query.set(views.param, view);
    const url = `${endpoint}?${query}${params}`;

    const {
        data: page,
        isLoading,
        isError,
        isPlaceholderData,
    } = useQuery({
        queryKey: [queryKey, 'table', url],
        queryFn: () => api.get<Paginated<T>>(url),
        // The old rows stay, dimmed, while the next page loads.
        placeholderData: keepPreviousData,
    });
    const rows = page?.data ?? [];

    // A page past the end (rows removed, a filter narrowed) moves back to the last.
    useEffect(() => {
        if (page && !isPlaceholderData && page.currentPage > page.lastPage && page.total > 0) update({ page: String(page.lastPage) });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [page, isPlaceholderData]);

    function setSort(next: Sort) {
        const isDefault = next.sort === defaultSort.sort && next.dir === defaultSort.dir;
        update({ sort: isDefault ? null : next.sort, dir: isDefault ? null : next.dir });
    }

    function toggleSort(id: string) {
        if (sort.sort !== id) return setSort({ sort: id, dir: 'asc' });
        // asc → desc → back to the list's default order.
        if (sort.dir === 'asc') return setSort({ sort: id, dir: 'desc' });
        setSort(sort.sort === defaultSort.sort && sort.dir === defaultSort.dir ? { sort: id, dir: 'asc' } : defaultSort);
    }

    const sorted = sort.sort !== defaultSort.sort || sort.dir !== defaultSort.dir;
    // "Nulstil" only when there is something to reset.
    const changed = sorted || search !== '';
    function reset() {
        setSearch('');
        update({ sort: null, dir: null, q: null });
    }

    const busy = isPlaceholderData;
    const busyClass = cn('transition-opacity', busy && 'pointer-events-none opacity-50');

    const table = useReactTable({
        data: rows,
        columns,
        getCoreRowModel: getCoreRowModel(),
        manualSorting: true,
        manualFiltering: true,
        manualPagination: true,
    });

    const pageIds = rows.map((row) => row.id);
    const pageTicked = selection ? pageIds.filter((id) => selection.selected.includes(id)).length : 0;
    function tick(id: number, checked: boolean) {
        if (!selection) return;
        selection.onChange(checked ? [...selection.selected, id] : selection.selected.filter((item) => item !== id));
    }
    function tickPage(checked: boolean) {
        if (!selection) return;
        const others = selection.selected.filter((id) => !pageIds.includes(id));
        selection.onChange(checked ? [...others, ...pageIds] : others);
    }
    const tickBox = (row: T) =>
        selection && (
            <Checkbox
                checked={selection.selected.includes(row.id)}
                onCheckedChange={(checked) => tick(row.id, checked === true)}
                onClick={(e) => e.stopPropagation()}
                aria-label={selection.label(row)}
            />
        );

    const viewBar = views && (
        <div
            role="group"
            aria-label={t('table_views')}
            // Phones: the row fades at the right edge, so it reads as scrollable.
            className="-mx-4 flex [scrollbar-width:none] gap-2 overflow-x-auto [mask-image:linear-gradient(to_right,black_calc(100%-2rem),transparent)] px-4 md:mx-0 md:gap-6 md:overflow-visible md:border-b md:[mask-image:none] md:px-0"
        >
            {views.options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={view === option.value}
                    onClick={() => update({ [views.param]: option.value === views.options[0].value ? null : option.value })}
                    className={cn(
                        'flex shrink-0 items-baseline gap-1.5 text-sm whitespace-nowrap transition-colors',
                        // Phones: pills that scroll sideways. Desktop: underlined tabs.
                        'min-h-10 rounded-full border px-3.5 py-2 md:-mb-px md:min-h-0 md:rounded-none md:border-0 md:border-b-2 md:px-0 md:pt-0 md:pb-2.5',
                        view === option.value
                            ? 'border-primary bg-primary text-primary-foreground md:border-foreground md:text-foreground md:bg-transparent md:font-medium'
                            : 'bg-background text-muted-foreground hover:text-foreground md:border-transparent md:bg-transparent',
                    )}
                >
                    {option.label}
                    {page?.counts?.[option.value] !== undefined && (
                        <span
                            className={cn(
                                'text-xs tabular-nums',
                                view === option.value ? 'md:text-muted-foreground opacity-70 md:opacity-100' : 'text-muted-foreground',
                            )}
                        >
                            {page.counts[option.value]}
                        </span>
                    )}
                </button>
            ))}
        </div>
    );

    const sortable = columns.filter((column) => column.meta?.sortable);
    const sortKey = (s: Sort) => `${s.sort}:${s.dir}`;
    const sortSelect = sortable.length > 0 && (
        <Select
            value={sortKey(sort)}
            onValueChange={(value) => {
                const [id, dir] = value.split(':');
                setSort({ sort: id, dir: dir as Sort['dir'] });
            }}
        >
            <SelectTrigger aria-label={t('table_sort')} className="w-auto">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {!sortable.some((column) => column.id === defaultSort.sort) && (
                    <SelectItem value={sortKey(defaultSort)}>{t('table_sort_default')}</SelectItem>
                )}
                {sortable.flatMap((column) =>
                    (['asc', 'desc'] as const).map((dir) => (
                        <SelectItem key={`${column.id}:${dir}`} value={`${column.id}:${dir}`}>
                            {t(dir === 'asc' ? 'table_sort_asc' : 'table_sort_desc', { column: column.header })}
                        </SelectItem>
                    )),
                )}
            </SelectContent>
        </Select>
    );

    const resetButton = changed && (
        <Button type="button" variant="ghost" onClick={reset}>
            {t('table_reset')}
        </Button>
    );

    const empty = <p className="text-muted-foreground px-3 py-6 text-center text-sm">{emptyText}</p>;

    return (
        <div className="space-y-4">
            {viewBar}

            <div className="flex flex-wrap items-start gap-2">
                <Input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={searchPlaceholder ?? t('table_search')}
                    aria-label={searchPlaceholder ?? t('table_search')}
                    className="min-w-0 flex-1 sm:w-72 sm:flex-none"
                />
                {isMobile ? (
                    // Phones: sorting and filters wait behind one button.
                    <Button
                        type="button"
                        variant={sorted ? 'secondary' : 'outline'}
                        className="h-10"
                        aria-expanded={filtersOpen}
                        onClick={() => setFiltersOpen(!filtersOpen)}
                    >
                        <SlidersHorizontal className="size-4" />
                        {t('table_filters')}
                    </Button>
                ) : (
                    <>
                        {toolbar}
                        {resetButton}
                    </>
                )}
                {bulkActions}
            </div>

            {toolbarBelow}

            {isMobile && filtersOpen && (
                <div className="bg-muted/40 flex flex-wrap gap-2 rounded-md border p-3">
                    {sortSelect}
                    {toolbar}
                    {resetButton}
                </div>
            )}

            {isLoading ? (
                <div className="space-y-2">
                    {Array.from({ length: 6 }).map((_, i) => (
                        <Skeleton key={i} className="h-10 w-full" />
                    ))}
                </div>
            ) : isError ? (
                <p className="text-destructive text-sm">{t('table_loading_failed')}</p>
            ) : isMobile ? (
                <ul className={cn('divide-y', mobileRow ? 'border-y' : 'rounded-md border', busyClass)} aria-busy={busy} aria-label={t('table_rows')}>
                    {table.getRowModel().rows.map((row) => {
                        const href = rowHref?.(row.original);

                        if (mobileRow) {
                            return (
                                <li key={row.id} className="flex items-center gap-3">
                                    {tickBox(row.original)}
                                    {href ? (
                                        // A real link: reachable by keyboard and screen reader, long-press works.
                                        <Link
                                            to={href}
                                            className="focus-visible:ring-ring/50 active:bg-muted/40 -mx-1 block min-w-0 flex-1 rounded-sm px-1 py-3 outline-none focus-visible:ring-[3px]"
                                        >
                                            {mobileRow(row.original)}
                                        </Link>
                                    ) : (
                                        <div className="min-w-0 flex-1 py-3">{mobileRow(row.original)}</div>
                                    )}
                                </li>
                            );
                        }

                        const cells = row.getVisibleCells();
                        const first = cells.find((cell) => (cell.column.columnDef.meta as DataTableColumn<T>['meta'])?.cardTitle) ?? cells[0];
                        const rest = cells.filter((cell) => cell !== first);

                        return (
                            <li
                                key={row.id}
                                className={cn('space-y-2 px-3 py-3 text-sm', href && 'active:bg-muted/30 cursor-pointer')}
                                onClick={href ? () => navigate(href) : undefined}
                            >
                                <div className="flex items-center gap-3 text-base">
                                    {tickBox(row.original)}
                                    <div className="min-w-0 flex-1">{flexRender(first.column.columnDef.cell, first.getContext())}</div>
                                </div>
                                <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                                    {rest.map((cell) => (
                                        <div key={cell.id} className="contents">
                                            <dt className="text-muted-foreground">{String(cell.column.columnDef.header)}</dt>
                                            <dd className="min-w-0 break-words">{flexRender(cell.column.columnDef.cell, cell.getContext())}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </li>
                        );
                    })}
                    {rows.length === 0 && <li>{empty}</li>}
                </ul>
            ) : (
                <div className={cn('overflow-x-auto', busyClass)} aria-busy={busy}>
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground border-b text-left text-xs">
                            {table.getHeaderGroups().map((group) => (
                                <tr key={group.id}>
                                    {selection && (
                                        <th className="w-8 px-3 pt-1 pb-2">
                                            <Checkbox
                                                checked={pageTicked === 0 ? false : pageTicked === pageIds.length ? true : 'indeterminate'}
                                                onCheckedChange={(checked) => tickPage(checked === true)}
                                                disabled={pageIds.length === 0}
                                                aria-label={t('table_select_page')}
                                            />
                                        </th>
                                    )}
                                    {group.headers.map((header) => {
                                        const meta = header.column.columnDef.meta as DataTableColumn<T>['meta'];
                                        const id = header.column.id;
                                        const active = sort.sort === id;

                                        return (
                                            <th
                                                key={header.id}
                                                className={cn('px-3 pt-1 pb-2 font-medium', meta?.className)}
                                                aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined}
                                            >
                                                {meta?.sortable ? (
                                                    <button
                                                        type="button"
                                                        className="group/sort hover:text-foreground inline-flex items-center gap-1"
                                                        onClick={() => toggleSort(id)}
                                                    >
                                                        {flexRender(header.column.columnDef.header, header.getContext())}
                                                        {active ? (
                                                            sort.dir === 'asc' ? (
                                                                <ArrowUp className="size-3.5" />
                                                            ) : (
                                                                <ArrowDown className="size-3.5" />
                                                            )
                                                        ) : (
                                                            // Only the sorted column shows its arrow.
                                                            <ArrowUpDown className="size-3.5 opacity-0 transition-opacity group-hover/sort:opacity-40 group-focus-visible/sort:opacity-40" />
                                                        )}
                                                    </button>
                                                ) : (
                                                    flexRender(header.column.columnDef.header, header.getContext())
                                                )}
                                            </th>
                                        );
                                    })}
                                </tr>
                            ))}
                        </thead>
                        <tbody className="divide-y border-b">
                            {table.getRowModel().rows.map((row) => {
                                const href = rowHref?.(row.original);

                                return (
                                    <tr
                                        key={row.id}
                                        className={cn('align-top', href && 'hover:bg-muted/40 cursor-pointer')}
                                        onClick={href ? () => navigate(href) : undefined}
                                    >
                                        {selection && <td className="px-3 py-2.5">{tickBox(row.original)}</td>}
                                        {row.getVisibleCells().map((cell) => (
                                            <td
                                                key={cell.id}
                                                className={cn('px-3 py-2.5', (cell.column.columnDef.meta as DataTableColumn<T>['meta'])?.className)}
                                            >
                                                {flexRender(cell.column.columnDef.cell, cell.getContext())}
                                            </td>
                                        ))}
                                    </tr>
                                );
                            })}
                            {rows.length === 0 && (
                                <tr>
                                    <td colSpan={columns.length + (selection ? 1 : 0)}>{empty}</td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
            )}

            {page && <Pager page={page} onPage={(next) => update({ page: next === 1 ? null : String(next) })} disabled={busy} />}
        </div>
    );
}
