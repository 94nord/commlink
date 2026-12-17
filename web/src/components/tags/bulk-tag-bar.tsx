import { api } from '@/api/client';
import TagPicker from '@/components/tags/tag-picker';
import { type TaggableType } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

/**
 * Shown when rows are ticked on a list: put a tag on all of them at once —
 * tagging people one by one is the pain this exists to remove.
 */
export default function BulkTagBar({ type, ids, onDone }: { type: TaggableType; ids: number[]; onDone: () => void }) {
    const { t } = useTranslation('tags');
    const queryClient = useQueryClient();

    const attach = useMutation({
        mutationFn: (tagId: number) => api.post(`/api/tags/${tagId}/attach`, { type, ids }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: [type === 'customer' ? 'customers' : 'cases'] });
            queryClient.invalidateQueries({ queryKey: ['tags'] });
            onDone();
        },
    });

    if (ids.length === 0) return null;

    return (
        <div className="flex items-center gap-3 rounded-lg border bg-neutral-50 px-3 py-2 text-sm dark:bg-neutral-900">
            <span className="font-medium">{t('selected', { count: ids.length })}</span>
            <TagPicker label={t('add_tag_to_selected')} onPick={(tag) => attach.mutate(tag.id)} />
            <Button type="button" variant="ghost" size="sm" onClick={onDone}>
                {t('clear_selection')}
            </Button>
        </div>
    );
}
