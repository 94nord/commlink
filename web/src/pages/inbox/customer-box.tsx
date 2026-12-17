import TagsField from '@/components/tags/tags-field';
import { tagLabel, type TagRef } from '@/components/tags/types';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef } from '@/pages/inbox/shared';
import { ChevronRight, FolderOpen } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * Who this is, in the firm's own terms: the person's tags (set right here)
 * and their open sager (docs/cases-plan.md, decision 24). Folded to one
 * line once there is a conversation to read, so it does not take the
 * timeline's room.
 */
export default function CustomerBox({
    customerId,
    tags,
    openCaseFiles,
    startsFolded,
}: {
    customerId: number;
    tags: TagRef[];
    openCaseFiles: CaseRef[];
    startsFolded: boolean;
}) {
    const { t } = useTranslation('inbox');
    const [open, setOpen] = useState(!startsFolded);

    const summary = [...openCaseFiles.map(caseLabel), ...tags.map(tagLabel)];

    return (
        <div className="border-b px-4 py-2 text-sm">
            <button
                type="button"
                className="text-muted-foreground hover:text-foreground flex w-full min-w-0 items-center gap-1.5 text-left text-xs"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                <ChevronRight className={`h-3.5 w-3.5 shrink-0 transition-transform ${open ? 'rotate-90' : ''}`} aria-hidden />
                <span className="shrink-0 font-medium">{t('customer_box')}</span>
                {!open && <span className="truncate">{summary.length > 0 ? `· ${summary.join(' · ')}` : `· ${t('customer_box_empty')}`}</span>}
            </button>

            {open && (
                <div className="mt-2 space-y-2 pl-5">
                    <TagsField type="customer" id={customerId} tags={tags} />
                    <div className="flex flex-wrap items-center gap-1.5">
                        {openCaseFiles.map((caseFile) => (
                            <Link
                                key={caseFile.id}
                                to={`/cases/${caseFile.id}`}
                                className="bg-muted hover:bg-muted/70 inline-flex max-w-[16rem] items-center gap-1 rounded px-1.5 py-0.5 text-xs"
                            >
                                <FolderOpen className="h-3 w-3 shrink-0" aria-hidden />
                                <span className="truncate">{caseLabel(caseFile)}</span>
                            </Link>
                        ))}
                        <Link to={`/customers/${customerId}`} className="text-muted-foreground text-xs underline-offset-2 hover:underline">
                            {openCaseFiles.length === 0 ? t('customer_box_no_cases') : t('customer_box_open_customer')}
                        </Link>
                    </div>
                </div>
            )}
        </div>
    );
}
