import { api } from '@/api/client';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { formatExact, formatTimestamp, type NoteItem } from '@/pages/inbox/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Pencil, StickyNote, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/**
 * A staff-only note, shown inline in the timeline. Right-aligned like an
 * outbound `Bubble` — it was written by the firm, just never sent — and
 * amber-tinted so it still reads at a glance as never having reached the
 * customer.
 *
 * Display only: editing happens in the composer at the bottom of the pane,
 * which is where all text in this app is typed. This card only says which
 * note that is (`isEditing`) and asks for it (`onEdit`).
 */
export default function NoteCard({
    note,
    conversationId,
    isEditing,
    onEdit,
}: {
    note: NoteItem;
    conversationId: number;
    isEditing: boolean;
    onEdit: () => void;
}) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();

    const destroy = useMutation({
        mutationFn: () => api.delete(`/api/conversations/${conversationId}/notes/${note.id}`),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['conversations'] }),
    });

    const wasEdited = note.updatedAt !== note.createdAt;

    return (
        <li className="flex justify-end">
            <div
                className={cn(
                    'max-w-[75%] rounded-xl border border-amber-300 bg-amber-100 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200',
                    // The composer below is holding this note's text, so say
                    // which one it came from.
                    isEditing && 'ring-2 ring-amber-500 dark:ring-amber-400',
                )}
            >
                <div className="mb-1 flex items-center justify-between gap-2">
                    <span className="flex items-center gap-1 text-xs font-semibold">
                        <StickyNote className="h-3 w-3" aria-hidden="true" />
                        {t('note_label')}
                    </span>

                    <div className="flex items-center gap-1">
                        <button type="button" className="rounded p-0.5 opacity-70 hover:opacity-100" onClick={onEdit} aria-label={t('edit_note')}>
                            <Pencil className="h-3.5 w-3.5" />
                        </button>

                        <Dialog>
                            <DialogTrigger asChild>
                                <button type="button" className="rounded p-0.5 opacity-70 hover:opacity-100" aria-label={t('delete_note')}>
                                    <Trash2 className="h-3.5 w-3.5" />
                                </button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogHeader>
                                    <DialogTitle>{t('delete_note_title')}</DialogTitle>
                                    <DialogDescription>{t('delete_note_body')}</DialogDescription>
                                </DialogHeader>
                                <DialogFooter>
                                    <Button type="button" variant="destructive" disabled={destroy.isPending} onClick={() => destroy.mutate()}>
                                        {t('delete_note')}
                                    </Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                {note.bodyHtml ? (
                    <div className="rich-body break-words" dangerouslySetInnerHTML={{ __html: note.bodyHtml }} />
                ) : (
                    <p className="break-words whitespace-pre-wrap">{note.body}</p>
                )}

                <div className="mt-2 text-xs opacity-80" title={formatExact(note.createdAt)}>
                    {note.author ? `${note.author.name} · ` : ''}
                    {formatTimestamp(note.createdAt)}
                    {wasEdited && ` · ${t('note_edited')}`}
                </div>
            </div>
        </li>
    );
}
