import { api } from '@/api/client';
import TagChip from '@/components/tags/tag-chip';
import TagPicker from '@/components/tags/tag-picker';
import { type TaggableType, type TagRef } from '@/components/tags/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';

/**
 * The tags on one record, with a picker to add and a cross to remove. Tags
 * are put on and taken off one at a time, through the same endpoints the
 * bulk actions use.
 */
export default function TagsField({ type, id, tags }: { type: TaggableType; id: number; tags: TagRef[] }) {
    const queryClient = useQueryClient();

    const change = useMutation({
        mutationFn: ({ tag, action }: { tag: TagRef; action: 'attach' | 'detach' }) => api.post(`/api/tags/${tag.id}/${action}`, { type, ids: [id] }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: [type === 'customer' ? 'customers' : type === 'case_file' ? 'cases' : 'conversations'] });
            queryClient.invalidateQueries({ queryKey: ['tags'] });
            // A conversation shows its customer's tags too.
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
        },
    });

    return (
        <div className="flex flex-wrap items-center gap-1.5">
            {tags.map((tag) => (
                <TagChip key={tag.id} tag={tag} onRemove={() => change.mutate({ tag, action: 'detach' })} />
            ))}
            <TagPicker exclude={tags.map((tag) => tag.id)} onPick={(tag) => change.mutate({ tag, action: 'attach' })} triggerVariant="ghost" />
        </div>
    );
}
