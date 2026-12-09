import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import Composer, { type ComposerHandle } from '@/pages/inbox/composer';
import { type NoteItem } from '@/pages/inbox/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * A plain-text note (no `bodyHtml` — one written before rich notes existed)
 * as a TipTap document rather than an HTML string. A `<` or `&` in ordinary
 * text would otherwise be parsed as markup the moment the editor took it.
 */
function plainTextDoc(text: string) {
    return { type: 'doc', content: [{ type: 'paragraph', content: text ? [{ type: 'text', text }] : [] }] };
}

/**
 * Writing a staff-only note, in the same box a reply is written in — new
 * ones and edits to existing ones both land here rather than opening an
 * editor up in the timeline, so there is only ever one place text is typed.
 *
 * The same rich editor as a reply, minus everything about *where* it goes: a
 * note isn't sent anywhere, so there is no channel, receiver or thread to
 * pick.
 *
 * `note` decides which it is. Its content is read once at mount, so the
 * caller must key this component by note id for switching between notes to
 * take effect.
 */
export default function NoteComposer({
    conversationId,
    note,
    onCancel,
}: {
    conversationId: number;
    /** The note being edited, or null to write a new one. */
    note: NoteItem | null;
    onCancel: () => void;
}) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();
    const composerRef = useRef<ComposerHandle>(null);
    const [isEmpty, setIsEmpty] = useState(note === null);
    const [error, setError] = useState<string | undefined>();

    const save = useMutation({
        mutationFn: () => {
            const composer = composerRef.current!;
            const payload = { body: composer.getText(), bodyHtml: composer.getHTML() };

            return note === null
                ? api.post(`/api/conversations/${conversationId}/notes`, payload)
                : api.patch(`/api/conversations/${conversationId}/notes/${note.id}`, payload);
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
            setError(undefined);
            // Back to the reply box once it's saved — the note is on the
            // timeline itself, so there is nothing left to do here.
            onCancel();
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('body') ?? err.message);
            else throw err;
        },
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                if (!isEmpty) save.mutate();
            }}
            className="border-t p-4"
        >
            {/* Which note is being changed, said plainly — the composer sits
                below the timeline, so without this an edit looks exactly
                like writing a new one. */}
            <p className="mb-2 text-xs font-medium text-amber-700 dark:text-amber-500">{note === null ? t('note_composing') : t('note_editing')}</p>

            <Composer
                ref={composerRef}
                placeholder={t('note_placeholder')}
                ariaLabel={t('note_aria')}
                canFormat
                autoFocus
                content={note === null ? undefined : (note.bodyHtml ?? plainTextDoc(note.body))}
                disabled={save.isPending}
                onSubmit={() => !isEmpty && save.mutate()}
                onEmptyChange={setIsEmpty}
            />
            <InputError message={error} className="mt-2" />

            <div className="mt-2 flex items-center justify-end gap-2">
                <Button type="button" variant="ghost" onClick={onCancel} disabled={save.isPending}>
                    {note === null ? t('back_to_reply') : t('cancel')}
                </Button>
                <Button disabled={save.isPending || isEmpty}>{t('save_note')}</Button>
            </div>
        </form>
    );
}
