import { Button } from '@/components/ui/button';
import type { Audience } from '@/pages/broadcasts/types';
import { Megaphone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * "Send til gruppe" on a tag-filtered list: a new udsendelse with this
 * list's side and tags already set on its picker (docs/cases-plan.md,
 * slice 5), so the same rows are there to pick.
 */
export default function SendToGroupButton({ tagIds, audience }: { tagIds: number[]; audience: Audience }) {
    const { t } = useTranslation('broadcasts');

    if (tagIds.length === 0) return null;

    const query = new URLSearchParams({ audience });
    tagIds.forEach((id) => query.append('tag', String(id)));

    return (
        <Button asChild variant="outline" size="sm">
            <Link to={`/inbox/broadcasts/new?${query}`}>
                <Megaphone className="h-4 w-4" aria-hidden />
                {t('send_to_group')}
            </Link>
        </Button>
    );
}
