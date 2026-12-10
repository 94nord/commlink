import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { ArrowDown, ArrowUp, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDay } from '../format';
import { type DraftSchedule, type TimeRow } from '../types';
import { type StepProps } from './shared';

/**
 * ② Tidsplan — visit days with their window, breaks, visit length, gap,
 * rounding, notice, an optional deadline, and the inspectors in tie-break
 * order with their own exceptions. Below it, the free times the rules
 * produce, per day, so the effect of a break or a gap shows before saving.
 */
export default function ScheduleStep({ draft, update, preview, options, errors }: StepProps) {
    const { t, i18n } = useTranslation('invitations');
    const schedule = draft.schedule;
    const setSchedule = (change: Partial<DraftSchedule>) => update({ schedule: { ...schedule, ...change } });

    const [newDate, setNewDate] = useState('');
    const [window, setWindow] = useState({ starts_at: '10:00', ends_at: '17:00' });

    // A deadline switched on before the preview knew the visit days starts
    // empty; it takes the default (end of the day before the first visit
    // day) as soon as there is one.
    useEffect(() => {
        if (draft.deadline === '' && preview?.default_deadline) update({ deadline: preview.default_deadline });
    }, [draft.deadline, preview?.default_deadline, update]);

    const sharedDays = schedule.days.filter((day) => day.staff_id === null);
    const dates = [...new Set(sharedDays.map((day) => day.date))].sort();

    function addDay() {
        if (!newDate || sharedDays.some((day) => day.date === newDate)) return;
        const days = [...schedule.days, { date: newDate, ...window, staff_id: null }].sort((a, b) => a.date.localeCompare(b.date));
        setSchedule({ days });
        setNewDate('');
    }

    function toggleStaff(id: number, on: boolean) {
        if (on) {
            setSchedule({ staff_ids: [...schedule.staff_ids, id] });
        } else {
            // A person leaving takes their own exceptions with them.
            setSchedule({
                staff_ids: schedule.staff_ids.filter((other) => other !== id),
                days: schedule.days.filter((day) => day.staff_id !== id),
                breaks: schedule.breaks.filter((row) => row.staff_id !== id),
            });
        }
    }

    function move(id: number, by: -1 | 1) {
        const ids = [...schedule.staff_ids];
        const from = ids.indexOf(id);
        const to = from + by;
        if (to < 0 || to >= ids.length) return;
        [ids[from], ids[to]] = [ids[to], ids[from]];
        setSchedule({ staff_ids: ids });
    }

    return (
        <div className="space-y-8">
            <section className="space-y-3" aria-labelledby="schedule-days">
                <h2 id="schedule-days" className="font-medium">
                    {t('days')}
                </h2>
                <div className="flex flex-wrap items-end gap-2">
                    <div className="grid gap-1">
                        <Label htmlFor="new-day">{t('add_day_date')}</Label>
                        <Input id="new-day" type="date" value={newDate} onChange={(e) => setNewDate(e.target.value)} className="w-44" />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="window-from">{t('window_from')}</Label>
                        <Input
                            id="window-from"
                            type="time"
                            value={window.starts_at}
                            onChange={(e) => setWindow({ ...window, starts_at: e.target.value })}
                            className="w-28"
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="window-to">{t('window_to')}</Label>
                        <Input
                            id="window-to"
                            type="time"
                            value={window.ends_at}
                            onChange={(e) => setWindow({ ...window, ends_at: e.target.value })}
                            className="w-28"
                        />
                    </div>
                    <Button type="button" variant="outline" onClick={addDay} disabled={!newDate}>
                        {t('add_day')}
                    </Button>
                </div>
                <InputError message={errors['schedule.days']?.[0]} />

                <TimeRows
                    rows={schedule.days}
                    staffId={null}
                    dated
                    dates={dates}
                    errorPrefix="schedule.days"
                    errors={errors}
                    onChange={(days) => setSchedule({ days: days as DraftSchedule['days'] })}
                    emptyText={t('no_days')}
                />
            </section>

            <section className="space-y-3" aria-labelledby="schedule-breaks">
                <h2 id="schedule-breaks" className="font-medium">
                    {t('breaks')}
                </h2>
                <TimeRows
                    rows={schedule.breaks}
                    staffId={null}
                    dates={dates}
                    errorPrefix="schedule.breaks"
                    errors={errors}
                    onChange={(breaks) => setSchedule({ breaks })}
                    emptyText={t('no_breaks')}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() =>
                        setSchedule({ breaks: [...schedule.breaks, { date: null, starts_at: '12:00', ends_at: '13:00', staff_id: null }] })
                    }
                >
                    {t('add_break')}
                </Button>
            </section>

            <section className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label={t('visits')}>
                <NumberField
                    id="visit-minutes"
                    label={t('field_visit_minutes')}
                    value={schedule.visit_minutes}
                    onChange={(visit_minutes) => setSchedule({ visit_minutes })}
                    error={errors['schedule.visit_minutes']?.[0]}
                />
                <NumberField
                    id="gap-minutes"
                    label={t('field_gap_minutes')}
                    value={schedule.gap_minutes}
                    onChange={(gap_minutes) => setSchedule({ gap_minutes })}
                    error={errors['schedule.gap_minutes']?.[0]}
                />
                <NumberField
                    id="notice-hours"
                    label={t('field_notice')}
                    value={schedule.notice_hours}
                    onChange={(notice_hours) => setSchedule({ notice_hours })}
                    error={errors['schedule.notice_hours']?.[0]}
                    help={t('field_notice_help')}
                />
                <div className="grid gap-2">
                    <Label>{t('field_rounding')}</Label>
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        value={String(schedule.rounding_minutes)}
                        onValueChange={(value) => value && setSchedule({ rounding_minutes: Number(value) as DraftSchedule['rounding_minutes'] })}
                        className="flex-wrap justify-start"
                    >
                        {(['0', '15', '30', '60'] as const).map((value) => (
                            <ToggleGroupItem key={value} value={value} className="px-2 text-xs">
                                {t(`rounding_${value}`)}
                            </ToggleGroupItem>
                        ))}
                    </ToggleGroup>
                </div>
            </section>

            <section className="space-y-2" aria-labelledby="schedule-deadline">
                <div className="flex items-center gap-2">
                    <Checkbox
                        id="schedule-deadline"
                        checked={draft.deadline !== null}
                        onCheckedChange={(checked) => update({ deadline: checked ? (preview?.default_deadline ?? '') : null })}
                    />
                    <Label htmlFor="schedule-deadline">{t('field_deadline')}</Label>
                </div>
                {draft.deadline !== null && (
                    <Input
                        type="datetime-local"
                        aria-label={t('field_deadline')}
                        value={draft.deadline}
                        onChange={(e) => update({ deadline: e.target.value || null })}
                        className="w-60"
                    />
                )}
                <p className="text-muted-foreground text-xs">{t('field_deadline_help')}</p>
                <InputError message={errors.deadline?.[0]} />
            </section>

            <section className="space-y-3" aria-labelledby="schedule-staff">
                <h2 id="schedule-staff" className="font-medium">
                    {t('inspectors')}
                </h2>
                <p className="text-muted-foreground text-xs">{t('inspectors_help')}</p>
                <ul className="divide-y rounded-xl border">
                    {[
                        ...schedule.staff_ids.map((id) => options.staff.find((member) => member.id === id)!).filter(Boolean),
                        ...options.staff.filter((member) => !schedule.staff_ids.includes(member.id)),
                    ].map((member) => {
                        const selected = schedule.staff_ids.includes(member.id);
                        const ownDays = schedule.days.filter((day) => day.staff_id === member.id);
                        const ownBreaks = schedule.breaks.filter((row) => row.staff_id === member.id);

                        return (
                            <li key={member.id} className="space-y-2 p-3">
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id={`staff-${member.id}`}
                                        checked={selected}
                                        onCheckedChange={(checked) => toggleStaff(member.id, checked === true)}
                                    />
                                    <Label htmlFor={`staff-${member.id}`} className="flex-1">
                                        {member.name}
                                    </Label>
                                    {selected && (
                                        <>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                onClick={() => move(member.id, -1)}
                                                aria-label={t('move_up')}
                                            >
                                                <ArrowUp className="h-4 w-4" />
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                onClick={() => move(member.id, 1)}
                                                aria-label={t('move_down')}
                                            >
                                                <ArrowDown className="h-4 w-4" />
                                            </Button>
                                        </>
                                    )}
                                </div>

                                {selected && (
                                    <details className="ml-6 text-sm" open={ownDays.length + ownBreaks.length > 0 || undefined}>
                                        <summary className="text-muted-foreground cursor-pointer">
                                            {t('exceptions', { count: ownDays.length + ownBreaks.length })}
                                        </summary>
                                        <div className="mt-2 space-y-3">
                                            <p className="text-muted-foreground text-xs">{t('exceptions_help')}</p>
                                            <TimeRows
                                                rows={schedule.days}
                                                staffId={member.id}
                                                dated
                                                dates={dates}
                                                errorPrefix="schedule.days"
                                                errors={errors}
                                                onChange={(days) => setSchedule({ days: days as DraftSchedule['days'] })}
                                                emptyText={t('no_own_days')}
                                            />
                                            <TimeRows
                                                rows={schedule.breaks}
                                                staffId={member.id}
                                                dates={dates}
                                                errorPrefix="schedule.breaks"
                                                errors={errors}
                                                onChange={(breaks) => setSchedule({ breaks })}
                                                emptyText={t('no_own_breaks')}
                                            />
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={dates.length === 0}
                                                    onClick={() =>
                                                        setSchedule({
                                                            days: [...schedule.days, { date: dates[0], ...window, staff_id: member.id }],
                                                        })
                                                    }
                                                >
                                                    {t('add_own_day')}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setSchedule({
                                                            breaks: [
                                                                ...schedule.breaks,
                                                                { date: null, starts_at: '12:00', ends_at: '13:00', staff_id: member.id },
                                                            ],
                                                        })
                                                    }
                                                >
                                                    {t('add_own_break')}
                                                </Button>
                                            </div>
                                        </div>
                                    </details>
                                )}
                            </li>
                        );
                    })}
                </ul>
                <InputError message={errors['schedule.staff_ids']?.[0]} />
            </section>

            <section className="space-y-2" aria-labelledby="schedule-preview">
                <h2 id="schedule-preview" className="font-medium">
                    {t('free_times_per_day')}
                </h2>
                {!preview || preview.days.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('no_free_times')}</p>
                ) : (
                    <div className="space-y-3">
                        {preview.days.map((day) => (
                            <div key={day.date}>
                                <p className="text-sm font-medium">
                                    {formatDay(day.date, i18n.language)} ·{' '}
                                    {t('count_times', { count: day.times.reduce((sum, time) => sum + time.free, 0) })}
                                </p>
                                <div className="mt-1 flex flex-wrap gap-1">
                                    {day.times.map((time) => (
                                        <span key={time.time} className="bg-muted rounded px-1.5 py-0.5 text-xs tabular-nums">
                                            {time.time}
                                            {time.free > 1 && <span className="text-muted-foreground"> ×{time.free}</span>}
                                        </span>
                                    ))}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}

function NumberField({
    id,
    label,
    value,
    onChange,
    error,
    help,
}: {
    id: string;
    label: string;
    value: number;
    onChange: (value: number) => void;
    error?: string;
    help?: string;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="number"
                min={0}
                inputMode="numeric"
                value={value}
                onChange={(e) => onChange(Number(e.target.value))}
                className="w-28"
            />
            {help && <p className="text-muted-foreground text-xs">{help}</p>}
            <InputError message={error} />
        </div>
    );
}

/**
 * The rows of one owner (`staffId` null = shared) out of a list that holds
 * everyone's, edited in place. `dated` rows always have a date; break rows
 * may apply to every day.
 */
function TimeRows({
    rows,
    staffId,
    dated = false,
    dates,
    errorPrefix,
    errors,
    onChange,
    emptyText,
}: {
    rows: TimeRow[];
    staffId: number | null;
    dated?: boolean;
    dates: string[];
    errorPrefix: string;
    errors: Record<string, string[]>;
    onChange: (rows: TimeRow[]) => void;
    emptyText: string;
}) {
    const { t, i18n } = useTranslation('invitations');
    const mine = rows.map((row, index) => ({ row, index })).filter(({ row }) => row.staff_id === staffId);

    if (mine.length === 0) return <p className="text-muted-foreground text-sm">{emptyText}</p>;

    const set = (index: number, change: Partial<TimeRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...change } : row)));

    return (
        <ul className="space-y-2">
            {mine.map(({ row, index }) => (
                <li key={index} className="flex flex-wrap items-center gap-2">
                    {dated && staffId === null ? (
                        <span className="w-36 text-sm">{formatDay(row.date!, i18n.language)}</span>
                    ) : (
                        <select
                            aria-label={t('row_date')}
                            value={row.date ?? ''}
                            onChange={(e) => set(index, { date: e.target.value || null })}
                            className="border-input h-9 w-36 rounded-md border bg-transparent px-2 text-sm"
                        >
                            {!dated && <option value="">{t('every_day')}</option>}
                            {dates.map((date) => (
                                <option key={date} value={date}>
                                    {formatDay(date, i18n.language)}
                                </option>
                            ))}
                        </select>
                    )}
                    <Input
                        type="time"
                        aria-label={t('window_from')}
                        value={row.starts_at}
                        onChange={(e) => set(index, { starts_at: e.target.value })}
                        className="w-28"
                    />
                    <span aria-hidden>–</span>
                    <Input
                        type="time"
                        aria-label={t('window_to')}
                        value={row.ends_at}
                        onChange={(e) => set(index, { ends_at: e.target.value })}
                        className="w-28"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={t('remove')}
                        onClick={() => {
                            // Removing a shared day removes everyone's own rows on it too.
                            const removed = rows[index];
                            onChange(
                                rows.filter(
                                    (other, i) =>
                                        i !== index &&
                                        !(
                                            dated &&
                                            staffId === null &&
                                            removed.date !== null &&
                                            other.date === removed.date &&
                                            other.staff_id !== null
                                        ),
                                ),
                            );
                        }}
                    >
                        <Trash2 className="h-4 w-4" />
                    </Button>
                    <InputError message={errors[`${errorPrefix}.${index}.ends_at`]?.[0] ?? errors[`${errorPrefix}.${index}.starts_at`]?.[0]} />
                </li>
            ))}
        </ul>
    );
}
