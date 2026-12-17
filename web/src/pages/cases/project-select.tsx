import { useTagPool } from '@/components/tags/types';
import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router-dom';

const NONE = 'none';

/**
 * A projekt to put a sag in, or to filter sager by: the firm's open
 * projekter, plus `keep` — an archived one the sag already sits in, or the
 * filter already names — so it still shows as chosen.
 */
export default function ProjectSelect({
    value,
    onChange,
    noneLabel,
    label,
    id,
    className,
}: {
    value: number | null;
    onChange: (projectId: number | null) => void;
    noneLabel: string;
    label: string;
    id?: string;
    className?: string;
}) {
    const { data: pool } = useTagPool();
    const projects = (pool?.projects ?? []).filter((project) => project.archivedAt === null || project.id === value);

    return (
        <Select value={value === null ? NONE : String(value)} onValueChange={(next) => onChange(next === NONE ? null : Number(next))}>
            <SelectTrigger id={id} className={cn('w-full', className)} aria-label={label}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent aria-label={label}>
                <SelectItem value={NONE}>{noneLabel}</SelectItem>
                {projects.length > 0 && <SelectSeparator />}
                {projects.map((project) => (
                    <SelectItem key={project.id} value={String(project.id)}>
                        {project.name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** The sager list's projekt filter, kept in the URL as `?project=12`. */
export function useProjectFilter(): { projectId: number | null; query: string } {
    const [searchParams] = useSearchParams();
    const raw = Number(searchParams.get('project'));
    const projectId = Number.isInteger(raw) && raw > 0 ? raw : null;
    return { projectId, query: projectId === null ? '' : `&project=${projectId}` };
}

export function ProjectFilter({ className }: { className?: string }) {
    const { t } = useTranslation('cases');
    const [searchParams, setSearchParams] = useSearchParams();
    const { projectId } = useProjectFilter();

    return (
        <ProjectSelect
            value={projectId}
            onChange={(next) => {
                const query = new URLSearchParams(searchParams);
                if (next === null) query.delete('project');
                else query.set('project', String(next));
                // A narrower list starts on its first page.
                query.delete('page');
                setSearchParams(query, { replace: true });
            }}
            noneLabel={t('all_projects')}
            label={t('filter_by_project')}
            className={cn('h-10 w-auto min-w-40', className)}
        />
    );
}
