import type { CaseRef } from '@/pages/inbox/shared';

/** Which list a picker shows. */
export type Audience = 'customers' | 'case_files';

/** What a broadcast's rows turned out to be (server: Broadcast::syncAudience). */
export type BroadcastAudience = Audience | 'mixed';

/** An udsendelse in the list (server: BroadcastController::summary). */
export interface BroadcastSummary {
    id: number;
    audience: BroadcastAudience;
    tagId: number | null;
    /** Set only on broadcasts made from a tag, before recipients were picked. */
    tagName: string | null;
    subject: string;
    sentAt: string | null;
    createdAt: string;
    author: string | null;
    counts?: { recipients: number; sent: number; failed: number; replied: number };
}

export interface BroadcastRecipientRow {
    id: number;
    status: 'pending' | 'sent' | 'failed' | 'skipped';
    customer: { id: number; name: string | null };
    caseFile: CaseRef | null;
    address: string | null;
    failure: string | null;
    sentAt: string | null;
    repliedAt: string | null;
    conversationId: number | null;
    threadId: number | null;
}

export interface BroadcastDetail extends BroadcastSummary {
    bodyHtml: string | null;
    /** What the recipients can fill: the sag ones only when some row is about a sag. */
    placeholders: string[];
    recipients: BroadcastRecipientRow[];
    /** People on more than one row — one per picked sag, plus themselves. */
    doubled: { customers: number; max: number };
    /** Rows to be sent to about no sag: who a sag placeholder needs a fallback for. */
    withoutCase: number;
}

/** What a picker has ticked, by list. */
export interface Picks {
    customers: Set<number>;
    caseFiles: Set<number>;
}
