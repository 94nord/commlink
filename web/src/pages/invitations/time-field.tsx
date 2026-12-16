import { Popover, PopoverAnchor, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import { ChevronDown, Clock, Timer } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/** Start times suggested in the list, every quarter hour of a working day. */
const QUARTER_HOURS = Array.from({ length: (22 - 6) * 4 }, (_, i) => {
    const minutes = 6 * 60 + i * 15;
    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
});

/** Visit lengths suggested in the list. */
const DURATIONS = [15, 20, 30, 45, 60, 75, 90, 120, 150, 180, 240];

/** The server's bounds on a booking's length (InvitationController: min 5, max 720). */
const MIN_MINUTES = 5;
const MAX_MINUTES = 720;

/**
 * What was typed as `HH:mm`, or null. Forgiving the way people type times:
 * "13:10", "13.10", "1310", "910" and "9" all read.
 */
export function parseTime(text: string): string | null {
    const value = text.trim().replace(/[.,]/g, ':');
    const match = /^(\d{1,2}):(\d{2})$/.exec(value) ?? /^(\d{1,2})(\d{2})$/.exec(value) ?? /^(\d{1,2})()$/.exec(value);
    if (!match) return null;
    const hours = Number(match[1]);
    const minutes = Number(match[2] || 0);
    if (hours > 23 || minutes > 59) return null;
    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

/** Whole minutes within the server's bounds, as typed ("50", "50 min"), or null. */
export function parseMinutes(text: string): string | null {
    const match = /^(\d{1,3})\s*(min\.?)?$/i.exec(text.trim());
    if (!match) return null;
    const minutes = Number(match[1]);
    return minutes >= MIN_MINUTES && minutes <= MAX_MINUTES ? String(minutes) : null;
}

/**
 * A value typed freely, with suggestions a click away — the list only
 * suggests, anything `parse` accepts is fine. Text that does not parse falls
 * back to the last good value when the field is left.
 */
function SuggestField({
    id,
    value,
    onChange,
    parse,
    options,
    icon,
    format = (value) => value,
    placeholder,
    listLabel,
    commitWhileTyping,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    parse: (text: string) => string | null;
    /** In ascending order; the list opens at the last one not after `value`. */
    options: { value: string; label: string; rank: number }[];
    icon: ReactNode;
    /** How a good value is shown when the field is not being typed in ("45" → "45 min."). */
    format?: (value: string) => string;
    placeholder?: string;
    listLabel: string;
    /** Whether a partly typed value is already meant ("13" is not yet 13:00, "50" is 50 minutes). */
    commitWhileTyping: (text: string) => boolean;
}) {
    const [text, setText] = useState(format(value));
    const [open, setOpen] = useState(false);
    const listRef = useRef<HTMLDivElement>(null);
    const typing = useRef(false);

    // Follow outside changes (a pick from the list, a dragged booking), but never rewrite what is being typed.
    useEffect(() => {
        if (!typing.current) setText(format(value));
    }, [value, format]);

    // Open the list at the chosen value, or the option just before a custom one, not at the top.
    useEffect(() => {
        if (!open) return;
        const current = options.find((option) => option.value === value)?.rank ?? rankOf(value);
        const nearest = [...options].reverse().find((option) => option.rank <= current) ?? options[0];
        requestAnimationFrame(() => listRef.current?.querySelector(`[data-value="${nearest.value}"]`)?.scrollIntoView({ block: 'center' }));
    }, [open, value, options]);

    const commit = () => {
        typing.current = false;
        const parsed = parse(text);
        setText(format(parsed ?? value));
        if (parsed && parsed !== value) onChange(parsed);
    };

    return (
        // Modal: the dialog locks scrolling outside itself, and the list is portalled out of it;
        // a modal popover takes the lock over and lets its own list scroll.
        <Popover modal open={open} onOpenChange={setOpen}>
            <PopoverAnchor asChild>
                <div className="border-input bg-background focus-within:ring-ring ring-offset-background flex h-10 w-full items-center rounded-md border pl-3 text-sm focus-within:ring-2 focus-within:ring-offset-2">
                    {icon}
                    <input
                        id={id}
                        inputMode="numeric"
                        autoComplete="off"
                        placeholder={placeholder}
                        className="placeholder:text-muted-foreground h-full min-w-0 flex-1 bg-transparent px-2 outline-hidden"
                        value={text}
                        onFocus={() => (typing.current = true)}
                        onChange={(event) => {
                            setText(event.target.value);
                            // Keep the form current while typing, so submitting without leaving the field uses what is shown.
                            const parsed = parse(event.target.value);
                            if (parsed && commitWhileTyping(event.target.value)) onChange(parsed);
                        }}
                        onBlur={commit}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') commit();
                        }}
                    />
                    <PopoverTrigger
                        className="text-muted-foreground hover:text-foreground focus-visible:bg-accent flex h-full items-center rounded-r-md px-3 focus-visible:outline-hidden"
                        aria-label={listLabel}
                        type="button"
                    >
                        <ChevronDown className="size-4 opacity-50" />
                    </PopoverTrigger>
                </div>
            </PopoverAnchor>
            <PopoverContent align="start" className="w-(--radix-popover-trigger-width) p-1" onOpenAutoFocus={(event) => event.preventDefault()}>
                <div ref={listRef} role="listbox" className="max-h-56 overflow-y-auto">
                    {options.map((option) => (
                        <button
                            key={option.value}
                            type="button"
                            role="option"
                            data-value={option.value}
                            aria-selected={option.value === value}
                            className={cn(
                                'hover:bg-accent hover:text-accent-foreground w-full rounded-sm px-2 py-1.5 text-left text-sm',
                                option.value === value && 'bg-accent font-medium',
                            )}
                            onClick={() => {
                                onChange(option.value);
                                setOpen(false);
                            }}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>
            </PopoverContent>
        </Popover>
    );
}

/** "13:10" → 790, "45" → 45: one scale for finding where a custom value sits in the list. */
function rankOf(value: string): number {
    const [hours, minutes] = value.split(':').map(Number);
    return minutes === undefined ? hours : hours * 60 + minutes;
}

const TIME_OPTIONS = QUARTER_HOURS.map((time) => ({ value: time, label: time, rank: rankOf(time) }));

/**
 * A start time, any minute — the admin is not bound by the schedule
 * (decision 20, "Book custom tid") — with the quarter hours suggested.
 */
export function TimeField({ id, value, onChange }: { id: string; value: string; onChange: (time: string) => void }) {
    const { t } = useTranslation('invitations');

    return (
        <SuggestField
            id={id}
            value={value}
            onChange={onChange}
            parse={parseTime}
            options={TIME_OPTIONS}
            icon={<Clock className="text-muted-foreground size-4 shrink-0" />}
            placeholder={t('calendar_time_placeholder')}
            listLabel={t('calendar_show_times')}
            commitWhileTyping={(text) => text.trim().length >= 4}
        />
    );
}

/** A visit length in whole minutes, any within the server's bounds, with the usual ones suggested. */
export function DurationField({ id, value, onChange }: { id: string; value: number; onChange: (minutes: number) => void }) {
    const { t } = useTranslation('invitations');
    const formatMinutes = useCallback((minutes: string) => t('calendar_minutes_value', { count: Number(minutes) }), [t]);
    // Stable between renders: the list re-centres whenever its options change.
    const options = useMemo(
        () => DURATIONS.map((minutes) => ({ value: String(minutes), label: t('calendar_minutes_value', { count: minutes }), rank: minutes })),
        [t],
    );

    return (
        <SuggestField
            id={id}
            value={String(value)}
            onChange={(minutes) => onChange(Number(minutes))}
            parse={parseMinutes}
            options={options}
            icon={<Timer className="text-muted-foreground size-4 shrink-0" />}
            format={formatMinutes}
            listLabel={t('calendar_show_durations')}
            commitWhileTyping={() => true}
        />
    );
}
