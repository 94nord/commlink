import { api } from '@/api/client';
import TagList from '@/components/tags/tag-list';
import { type TaggableType, type TagRef } from '@/components/tags/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';

/**
 * The tags on one record — a customer, a sag or a conversation — through
 * the shared `TagList`. Tags are put on and taken off one at a time,
 * through the same endpoints the bulk actions use.
 */
export default function TagsField({ type, id, tags, className }: { type: TaggableType; id: number; tags: TagRef[]; className?: string }) {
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
        <TagList
            tags={tags}
            onAdd={(tag) => change.mutate({ tag, action: 'attach' })}
            onRemove={(tag) => change.mutate({ tag, action: 'detach' })}
            className={className}
        />
    );
}
