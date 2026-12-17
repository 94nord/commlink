import { api } from '@/api/client';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef, MessageItem } from '@/pages/inbox/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { ChevronDown, FolderOpen } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * The sag a message is about, as a chip on the message — and the one click
 * that changes or clears it (docs/cases-plan.md, decision 15). A message
 * without a sag shows only a quiet "Link to case", and only while the
 * person has an open sag to link it to.
 */
export function CaseFileChip({
    message,
    conversationId,
    openCaseFiles,
    className,
}: {
    message: MessageItem;
    conversationId: number;
    openCaseFiles: CaseRef[];
    className?: string;
}) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();

    const relink = useMutation({
        mutationFn: (caseFileId: number | null) => api.patch(`/api/conversations/${conversationId}/messages/${message.id}`, { caseFileId }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['conversations', conversationId] });
            queryClient.invalidateQueries({ queryKey: ['cases'] });
        },
    });

    const current = message.caseFile;
    const choices = openCaseFiles.filter((item) => item.id !== current?.id);

    if (current === null && choices.length === 0) return null;

    const menu = (
        <DropdownMenuContent align="start">
            {choices.map((item) => (
                <DropdownMenuItem key={item.id} onSelect={() => relink.mutate(item.id)}>
                    {caseLabel(item)}
                </DropdownMenuItem>
            ))}
            {current && (
                <>
                    {choices.length > 0 && <DropdownMenuSeparator />}
                    <DropdownMenuItem onSelect={() => relink.mutate(null)}>{t('case_remove')}</DropdownMenuItem>
                </>
            )}
        </DropdownMenuContent>
    );

    if (current === null) {
        return (
            <DropdownMenu>
                <DropdownMenuTrigger
                    className={cn(
                        'text-muted-foreground hover:text-foreground flex items-center gap-1 text-xs opacity-0 group-hover:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100',
                        className,
                    )}
                    disabled={relink.isPending}
                >
                    <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
                    {t('case_link')}
                </DropdownMenuTrigger>
                {menu}
            </DropdownMenu>
        );
    }

    return (
        <p className={cn('text-muted-foreground flex items-center gap-1 text-xs font-medium', className)}>
            <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
            <Link to={`/cases/${current.id}`} className="truncate underline-offset-2 hover:underline">
                {caseLabel(current)}
            </Link>
            <DropdownMenu>
                <DropdownMenuTrigger
                    className="hover:text-foreground rounded p-0.5"
                    aria-label={t('case_chip_change')}
                    title={t('case_chip_change')}
                    disabled={relink.isPending}
                >
                    <ChevronDown className="h-3.5 w-3.5" aria-hidden />
                </DropdownMenuTrigger>
                {menu}
            </DropdownMenu>
        </p>
    );
}
