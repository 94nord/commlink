import type { CaseRef } from '@/pages/inbox/shared';

export type Audience = 'customers' | 'case_files';

/** An udsendelse in the list (server: BroadcastController::summary). */
export interface BroadcastSummary {
    id: number;
    audience: Audience;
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
    placeholders: string[];
    recipients: BroadcastRecipientRow[];
    /** People on more than one row — only possible when sending to sager. */
    doubled: { customers: number; max: number };
    /** Set while this side has nobody but the other does. */
}
