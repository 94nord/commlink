import { tagLabel, type TagRef } from '@/components/tags/types';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef } from '@/pages/inbox/shared';
import { FolderOpen } from 'lucide-react';

/** How many chips a row shows before the rest become "+N". */
const SHOWN = 2;

/**
 * The sag the conversation last spoke about, then the person's tags — two
 * at most, the rest counted (docs/cases-plan.md, decision 25). Plain text,
 * not links: the whole row is already one.
 */
export function RowChips({ caseFile, tags }: { caseFile: CaseRef | null; tags: TagRef[] }) {
    const chips = [
        ...(caseFile ? [{ key: `case-${caseFile.id}`, label: caseLabel(caseFile), isCase: true }] : []),
        ...tags.map((tag) => ({ key: `tag-${tag.id}`, label: tagLabel(tag), isCase: false })),
    ];

    if (chips.length === 0) return null;

    const shown = chips.slice(0, SHOWN);
    const rest = chips.length - shown.length;

    return (
        <div className="mt-1 flex min-w-0 items-center gap-1">
            {shown.map((chip) => (
                <span
                    key={chip.key}
                    className="bg-muted text-muted-foreground inline-flex max-w-[10rem] min-w-0 items-center gap-1 rounded px-1.5 py-0.5 text-xs"
                >
                    {chip.isCase && <FolderOpen className="h-3 w-3 shrink-0" aria-hidden />}
                    <span className="truncate">{chip.label}</span>
                </span>
            ))}
            {rest > 0 && <span className="text-muted-foreground shrink-0 text-xs">+{rest}</span>}
        </div>
    );
}
