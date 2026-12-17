import { Button } from '@/components/ui/button';
import type { Audience } from '@/pages/broadcasts/types';
import { Megaphone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

/**
 * "Send til gruppe" on a list filtered to one tag: a new udsendelse with
 * that tag and this list's side already picked (docs/cases-plan.md,
 * slice 5). An udsendelse goes to one tag, so with several filtered there
 * is nothing to offer.
 */
export default function SendToGroupButton({ tagIds, audience }: { tagIds: number[]; audience: Audience }) {
    const { t } = useTranslation('broadcasts');

    if (tagIds.length !== 1) return null;

    return (
        <Button asChild variant="outline" size="sm">
            <Link to={`/inbox/broadcasts/new?tag=${tagIds[0]}&audience=${audience}`}>
                <Megaphone className="h-4 w-4" aria-hidden />
                {t('send_to_group')}
            </Link>
        </Button>
    );
}
