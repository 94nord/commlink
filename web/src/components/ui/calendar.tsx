import { ChevronLeft, ChevronRight } from 'lucide-react';
import * as React from 'react';
import { DayPicker } from 'react-day-picker';

import { buttonVariants } from '@/components/ui/button';
import { cn } from '@/lib/utils';

/** A month grid (react-day-picker v9), styled to match the app's buttons. */
function Calendar({ className, classNames, showOutsideDays = true, ...props }: React.ComponentProps<typeof DayPicker>) {
    return (
        <DayPicker
            showOutsideDays={showOutsideDays}
            className={cn('p-1', className)}
            classNames={{
                months: 'relative flex flex-col gap-4',
                month: 'flex flex-col gap-4',
                month_caption: 'flex h-8 items-center justify-center',
                caption_label: 'text-sm font-medium first-letter:uppercase',
                nav: 'absolute inset-x-0 top-0 z-10 flex items-center justify-between',
                button_previous: cn(buttonVariants({ variant: 'ghost' }), 'size-8 p-0'),
                button_next: cn(buttonVariants({ variant: 'ghost' }), 'size-8 p-0'),
                month_grid: 'w-full border-collapse',
                weekdays: 'flex',
                weekday: 'text-muted-foreground w-9 text-[0.8rem] font-normal',
                week: 'mt-1 flex w-full',
                day: 'size-9 p-0 text-center text-sm',
                day_button: cn(buttonVariants({ variant: 'ghost' }), 'size-9 p-0 font-normal aria-selected:opacity-100'),
                selected:
                    '[&>button]:bg-primary [&>button]:text-primary-foreground [&>button]:hover:bg-primary [&>button]:hover:text-primary-foreground rounded-md',
                today: '[&>button]:bg-accent [&>button]:text-accent-foreground rounded-md',
                outside: 'text-muted-foreground opacity-50',
                disabled: 'text-muted-foreground opacity-50',
                hidden: 'invisible',
                ...classNames,
            }}
            components={{
                Chevron: ({ orientation }) => (orientation === 'left' ? <ChevronLeft className="size-4" /> : <ChevronRight className="size-4" />),
            }}
            {...props}
        />
    );
}

export { Calendar };
