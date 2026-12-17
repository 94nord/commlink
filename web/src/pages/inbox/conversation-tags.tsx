import { api } from '@/api/client';
import TagChip from '@/components/tags/tag-chip';
import type { TagRef } from '@/components/tags/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

/**
 * The conversation's own tags, under its header — what is going on with
 * this person now. They are put on from the composer as a reply goes out;
 * here they can be taken off. Kept through archiving.
 */
export default function ConversationTags({ conversationId, tags }: { conversationId: number; tags: TagRef[] }) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();

    const detach = useMutation({
        mutationFn: (tag: TagRef) => api.post(`/api/tags/${tag.id}/detach`, { type: 'conversation', ids: [conversationId] }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
            queryClient.invalidateQueries({ queryKey: ['tags'] });
        },
    });

    if (tags.length === 0) return null;

    return (
        <div className="flex flex-wrap items-center gap-1.5 border-b px-4 py-2" aria-label={t('conversation_tags')}>
            {tags.map((tag) => (
                <TagChip key={tag.id} tag={tag} onRemove={() => detach.mutate(tag)} />
            ))}
        </div>
    );
}
