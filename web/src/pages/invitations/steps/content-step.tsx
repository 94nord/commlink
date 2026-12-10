import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import Composer, { type ComposerHandle } from '@/pages/inbox/composer';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { EmailPreview, type StepProps } from './shared';

/**
 * ① Indhold — the title (internal), the subject and the body, with the
 * placeholders as chips that insert at the cursor. `{deadline}` is offered
 * only while there is a deadline to fill it with.
 */
export default function ContentStep({ draft, update, preview, options, errors }: StepProps) {
    const { t } = useTranslation('invitations');
    const composer = useRef<ComposerHandle>(null);
    const placeholders = [...options.placeholders, ...(draft.deadline ? ['deadline'] : [])];

    return (
        <div className="grid gap-6 xl:grid-cols-2">
            <div className="space-y-4">
                <div className="grid gap-2">
                    <Label htmlFor="invitation-title">{t('field_title')}</Label>
                    <Input
                        id="invitation-title"
                        value={draft.title}
                        onChange={(e) => update({ title: e.target.value })}
                        placeholder={t('field_title_placeholder')}
                    />
                    <p className="text-muted-foreground text-xs">{t('field_title_help')}</p>
                    <InputError message={errors.title?.[0]} />
                </div>

                <div className="grid gap-2">
                    <Label>{t('field_body')}</Label>
                    <div className="flex flex-wrap gap-1" aria-label={t('placeholders')}>
                        {placeholders.map((name) => (
                            <button
                                key={name}
                                type="button"
                                // Keep focus and the cursor in the editor: a
                                // chip that took focus would leave Enter
                                // pressing the chip again instead of the text.
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => composer.current?.insertText(`{${name}}`)}
                                className="bg-muted hover:bg-muted/70 rounded-full px-2 py-0.5 font-mono text-xs"
                            >
                                {`{${name}}`}
                            </button>
                        ))}
                    </div>
                    <div className="rounded-md border">
                        <Composer
                            ref={composer}
                            placeholder={t('field_body_placeholder')}
                            ariaLabel={t('field_body')}
                            canFormat
                            content={draft.body_html}
                            onEmptyChange={() => {}}
                            onChange={(html) => update({ body_html: html })}
                            subject={{
                                value: draft.subject,
                                placeholder: t('field_subject_placeholder'),
                                label: t('field_subject'),
                                onChange: (subject) => update({ subject }),
                            }}
                        />
                    </div>
                    <p className="text-muted-foreground text-xs">{t('field_body_help')}</p>
                    <InputError message={errors.subject?.[0] ?? errors.body_html?.[0]} />
                </div>
            </div>

            <div className="space-y-2">
                <p className="text-sm font-medium">{t('email_preview')}</p>
                <EmailPreview preview={preview} label={t('email_preview')} />
            </div>
        </div>
    );
}
