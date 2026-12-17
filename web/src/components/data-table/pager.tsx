import type { Paginated } from '@/components/data-table/types';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/** 1 … 4 5 6 … 12: the first, the last and the pages next to the current. */
function pageNumbers(current: number, last: number): (number | '…')[] {
    const pages = new Set([1, last, current - 1, current, current + 1]);
    const sorted = [...pages].filter((page) => page >= 1 && page <= last).sort((a, b) => a - b);

    return sorted.flatMap((page, index) => (index > 0 && page - sorted[index - 1] > 1 ? (['…', page] as const) : [page]));
}

/**
 * Paging under every list, shown whenever there are rows: how many, which
 * page, and a way to move. It sticks to the bottom of the screen while a
 * long list scrolls past. Numbers hide on phones, where "Side x af y"
 * takes their place.
 */
export default function Pager({
    page,
    onPage,
    disabled = false,
    className,
}: {
    page: Pick<Paginated<unknown>, 'currentPage' | 'lastPage' | 'total' | 'from' | 'to'>;
    onPage: (page: number) => void;
    disabled?: boolean;
    className?: string;
}) {
    const { t } = useTranslation('common');

    if (page.total === 0) return null;

    const { currentPage: current, lastPage: last } = page;

    return (
        <nav
            aria-label={t('pager_pages')}
            className={cn(
                'bg-background/95 supports-[backdrop-filter]:bg-background/80 text-muted-foreground sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-2 border-t py-2 text-sm backdrop-blur',
                className,
            )}
        >
            {/* Read out when the list changes (a view, a search, a page). */}
            <span role="status" aria-live="polite">
                {t('pager_showing', { from: page.from, to: page.to, total: page.total })}
            </span>
            <div className="flex items-center gap-1">
                <Button
                    variant="outline"
                    size="sm"
                    // 40px to tap on a phone.
                    className="h-10 min-w-10 sm:h-8 sm:min-w-0"
                    disabled={disabled || current <= 1}
                    onClick={() => onPage(current - 1)}
                    aria-label={t('pager_previous')}
                >
                    <ChevronLeft className="size-4" />
                    <span className="hidden sm:inline">{t('pager_previous')}</span>
                </Button>
                <span className="px-2 sm:hidden">{t('pager_page_of', { page: current, last })}</span>
                {pageNumbers(current, last).map((number, index) =>
                    number === '…' ? (
                        <span key={`gap-${index}`} className="hidden px-1 sm:inline">
                            …
                        </span>
                    ) : (
                        <Button
                            key={number}
                            variant={number === current ? 'secondary' : 'ghost'}
                            size="sm"
                            className="hidden min-w-8 sm:inline-flex"
                            disabled={disabled}
                            aria-current={number === current ? 'page' : undefined}
                            onClick={() => onPage(number)}
                        >
                            {number}
                        </Button>
                    ),
                )}
                <Button
                    variant="outline"
                    size="sm"
                    className="h-10 min-w-10 sm:h-8 sm:min-w-0"
                    disabled={disabled || current >= last}
                    onClick={() => onPage(current + 1)}
                    aria-label={t('pager_next')}
                >
                    <span className="hidden sm:inline">{t('pager_next')}</span>
                    <ChevronRight className="size-4" />
                </Button>
            </div>
        </nav>
    );
}
