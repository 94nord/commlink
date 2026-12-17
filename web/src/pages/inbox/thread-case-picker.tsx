import { api } from '@/api/client';
import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from '@/components/ui/select';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef, ConversationThread } from '@/pages/inbox/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { FolderOpen } from 'lucide-react';
import { useTranslation } from 'react-i18next';

const NONE = 'none';

/**
 * Which sag one thread is about. Linking moves the thread's messages to the
 * sag, and new ones in it follow; taking it off lets them go again. Shown
 * only when the person has a sag to pick, or the thread already has one.
 */
export default function ThreadCasePicker({
    conversationId,
    thread,
    openCaseFiles,
}: {
    conversationId: number;
    thread: ConversationThread;
    openCaseFiles: CaseRef[];
}) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();

    const link = useMutation({
        mutationFn: (caseFileId: number | null) => api.patch(`/api/conversations/${conversationId}/threads/${thread.id}`, { caseFileId }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
            queryClient.invalidateQueries({ queryKey: ['cases'] });
        },
    });

    const current = thread.caseFile;
    // A closed sag the thread is linked to stays in the list, so the
    // trigger can still name it.
    const choices = current && !openCaseFiles.some((item) => item.id === current.id) ? [current, ...openCaseFiles] : openCaseFiles;

    if (choices.length === 0) return null;

    return (
        <Select
            value={current ? String(current.id) : NONE}
            onValueChange={(value) => link.mutate(value === NONE ? null : Number(value))}
            disabled={link.isPending}
        >
            <SelectTrigger className="h-8 w-auto max-w-[16rem] min-w-0 shrink-0 gap-1.5 px-2.5" aria-label={t('thread_case_label')}>
                <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
                <SelectValue />
            </SelectTrigger>
            <SelectContent aria-label={t('thread_case_label')}>
                <SelectItem value={NONE}>{t('thread_case_none')}</SelectItem>
                <SelectSeparator />
                {choices.map((item) => (
                    <SelectItem key={item.id} value={String(item.id)}>
                        {caseLabel(item)}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
