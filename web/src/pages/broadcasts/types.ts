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
    /** Null while the broadcast is not saved. */
    id: number | null;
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

/** The rows, saved or not, and what they mean for the message (server: BroadcastController::recipientList). */
export interface RecipientList {
    audience: BroadcastAudience;
    /** What the recipients can fill: the sag ones only when some row is about a sag. */
    placeholders: string[];
    recipients: BroadcastRecipientRow[];
    /** People on more than one row — one per picked sag, plus themselves. */
    doubled: { customers: number; max: number };
    /** Rows to be sent to about no sag: who a sag placeholder needs a fallback for. */
    withoutCase: number;
}

export interface BroadcastDetail extends BroadcastSummary, RecipientList {
    audience: BroadcastAudience;
    bodyHtml: string | null;
}

/** The message as the API takes it. */
export interface BroadcastMessage {
    subject: string;
    body_html: string;
}

/** What a picker has ticked, by list. */
export interface Picks {
    customers: Set<number>;
    caseFiles: Set<number>;
}
