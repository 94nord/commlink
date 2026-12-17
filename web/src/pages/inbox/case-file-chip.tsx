import { cn } from '@/lib/utils';
import { caseLabel } from '@/pages/cases/types';
import type { CaseRef } from '@/pages/inbox/shared';
import { FolderOpen } from 'lucide-react';
import { Link } from 'react-router-dom';

/**
 * The sag a message is about, as a quiet link on the message. Read only:
 * a message gets its sag when it is sent from the sag's page, or through
 * email threading — never by picking one on each message.
 */
export function CaseFileChip({ caseFile, className }: { caseFile: CaseRef | null; className?: string }) {
    if (caseFile === null) return null;

    return (
        <p className={cn('text-muted-foreground flex items-center gap-1 text-xs font-medium', className)}>
            <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
            <Link to={`/cases/${caseFile.id}`} className="truncate underline-offset-2 hover:underline">
                {caseLabel(caseFile)}
            </Link>
        </p>
    );
}
