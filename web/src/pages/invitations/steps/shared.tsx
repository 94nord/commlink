import { type Draft, type InvitationOptions, type Preview } from '../types';

export interface StepProps {
    draft: Draft;
    update: (change: Partial<Draft>) => void;
    preview: Preview | undefined;
    options: InvitationOptions;
    errors: Record<string, string[]>;
}

/**
 * The email as one recipient will see it. A sandboxed frame: the body is
 * the firm's own HTML, sanitized by the server, and still has no business
 * running anything in this page.
 */
export function EmailPreview({ preview, label }: { preview: Preview | undefined; label: string }) {
    return (
        <div className="overflow-hidden rounded-xl border">
            <div className="bg-muted/50 border-b px-3 py-2 text-sm font-medium">{preview?.email.subject || '—'}</div>
            <iframe
                title={label}
                sandbox=""
                srcDoc={`<!doctype html><meta charset="utf-8"><body style="font-family:system-ui,sans-serif;font-size:14px;line-height:1.5;margin:12px">${preview?.email.html ?? ''}</body>`}
                className="h-72 w-full bg-white"
            />
        </div>
    );
}
