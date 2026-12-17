import { type TagRef } from '@/components/tags/types';

/** A sag as the API presents it (server: CaseFileController::present). */
export interface CaseFile {
    id: number;
    title: string;
    reference: string | null;
    address: string | null;
    status: 'open' | 'closed';
    closedAt: string | null;
    createdAt: string;
    updatedAt: string;
    customer: { id: number; name: string };
    /** The projekt the sag belongs to, directly — not through its tags. */
    project: { id: number; name: string; archivedAt: string | null } | null;
    tags: TagRef[];
}

/** "1042 · Vandskade" — the case number first when there is one, as people say it. */
export function caseLabel(caseFile: Pick<CaseFile, 'title' | 'reference'>): string {
    return caseFile.reference ? `${caseFile.reference} · ${caseFile.title}` : caseFile.title;
}
