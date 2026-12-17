import TagsField from '@/components/tags/tags-field';
import type { TagRef } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef, ConversationIdentity } from '@/pages/inbox/shared';
import { FolderOpen, UserRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * Who this is, in the firm's own terms: the person's addresses, their tags
 * (set right here) and their open sager (docs/cases-plan.md, decision 24).
 * A button in the conversation header opens it as a panel from the right,
 * like the full email, so it never takes the timeline's room.
 */
export default function CustomerSheet({
    customerId,
    name,
    identities,
    tags,
    openCaseFiles,
}: {
    customerId: number;
    name: string;
    identities: ConversationIdentity[];
    tags: TagRef[];
    openCaseFiles: CaseRef[];
}) {
    const { t } = useTranslation('inbox');
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button variant="outline" size="sm" className="shrink-0" onClick={() => setOpen(true)}>
                <UserRound className="h-4 w-4" />
                {t('customer_box')}
            </Button>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent side="right" className="flex w-full flex-col gap-0 p-0 sm:max-w-md">
                    <SheetHeader className="border-b px-6 py-4 text-left">
                        <SheetTitle className="pr-8 text-base">{name}</SheetTitle>
                        <SheetDescription className="sr-only">{t('customer_box_description')}</SheetDescription>
                    </SheetHeader>

                    <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-6 py-4 text-sm">
                        {identities.length > 0 && (
                            <section className="space-y-1.5">
                                <h3 className="text-muted-foreground text-xs font-medium">{t('customer_box_addresses')}</h3>
                                <ul className="space-y-1">
                                    {identities.map((identity) => (
                                        <li key={identity.id} className={identity.status === 'active' ? '' : 'text-muted-foreground'}>
                                            {identity.value}
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}

                        <section className="space-y-1.5">
                            <h3 className="text-muted-foreground text-xs font-medium">{t('customer_box_tags')}</h3>
                            <TagsField type="customer" id={customerId} tags={tags} />
                        </section>

                        <section className="space-y-1.5">
                            <h3 className="text-muted-foreground text-xs font-medium">{t('customer_box_cases')}</h3>
                            {openCaseFiles.length === 0 ? (
                                <p className="text-muted-foreground">{t('customer_box_no_open_cases')}</p>
                            ) : (
                                <ul className="space-y-1">
                                    {openCaseFiles.map((caseFile) => (
                                        <li key={caseFile.id}>
                                            <Link
                                                to={`/cases/${caseFile.id}`}
                                                className="inline-flex max-w-full items-center gap-1.5 hover:underline"
                                            >
                                                <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
                                                <span className="truncate">{caseLabel(caseFile)}</span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    </div>

                    <div className="border-t px-6 py-3">
                        <Button variant="outline" size="sm" asChild>
                            <Link to={`/customers/${customerId}`}>{t('customer_box_open_customer')}</Link>
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}
