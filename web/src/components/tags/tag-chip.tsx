import { tagLabel, type TagRef } from '@/components/tags/types';
import { cn } from '@/lib/utils';
import { X } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/**
 * A tag on a record. The projekt is shown faintly in front, so two "Afd. 12"
 * from different projekter can be told apart.
 */
export default function TagChip({ tag, onRemove, className }: { tag: TagRef; onRemove?: () => void; className?: string }) {
    const { t } = useTranslation('tags');

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1 rounded-full border bg-neutral-50 px-2 py-0.5 text-xs text-neutral-700 dark:bg-neutral-900 dark:text-neutral-300',
                className,
            )}
            title={tagLabel(tag)}
        >
            {tag.projectName && <span className="truncate text-neutral-400">{tag.projectName} /</span>}
            <span className="truncate">{tag.name}</span>
            {onRemove && (
                <button
                    type="button"
                    onClick={onRemove}
                    className="-mr-1 rounded-full p-0.5 text-neutral-400 hover:text-neutral-700 dark:hover:text-neutral-200"
                    aria-label={t('remove_tag', { tag: tagLabel(tag) })}
                >
                    <X className="h-3 w-3" />
                </button>
            )}
        </span>
    );
}
