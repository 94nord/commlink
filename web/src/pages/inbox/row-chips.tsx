import { tagChipClass } from '@/components/tags/colors';
import { tagLabel, type TagRef } from '@/components/tags/types';
import { cn } from '@/lib/utils';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef } from '@/pages/inbox/shared';
import { FolderOpen } from 'lucide-react';

/** How many chips a row shows before the rest become "+N". */
const SHOWN = 2;

/**
 * The conversation's own tags first — what is going on now — then the sag
 * it last spoke about, then the person's tags: two at most, the rest
 * counted (docs/cases-plan.md, decision 25). Tags in their colours. Plain
 * text, not links: the whole row is already one.
 */
export function RowChips({ caseFile, tags, conversationTags = [] }: { caseFile: CaseRef | null; tags: TagRef[]; conversationTags?: TagRef[] }) {
    const asChip = (tag: TagRef) => ({ key: `tag-${tag.id}`, label: tagLabel(tag), isCase: false, color: tag.color as string | undefined });
    const seen = new Set(conversationTags.map((tag) => tag.id));
    const chips = [
        ...conversationTags.map(asChip),
        ...(caseFile ? [{ key: `case-${caseFile.id}`, label: caseLabel(caseFile), isCase: true, color: undefined }] : []),
        // A tag on both the conversation and the person is shown once.
        ...tags.filter((tag) => !seen.has(tag.id)).map(asChip),
    ];

    if (chips.length === 0) return null;

    const shown = chips.slice(0, SHOWN);
    const rest = chips.length - shown.length;

    return (
        <div className="mt-1 flex min-w-0 items-center gap-1">
            {shown.map((chip) => (
                <span
                    key={chip.key}
                    className={cn(
                        'inline-flex max-w-[10rem] min-w-0 items-center gap-1 rounded border px-1.5 py-0.5 text-xs',
                        chip.isCase ? 'bg-muted text-muted-foreground border-transparent' : tagChipClass(chip.color),
                    )}
                >
                    {chip.isCase && <FolderOpen className="h-3 w-3 shrink-0" aria-hidden />}
                    <span className="truncate">{chip.label}</span>
                </span>
            ))}
            {rest > 0 && <span className="text-muted-foreground shrink-0 text-xs">+{rest}</span>}
        </div>
    );
}
