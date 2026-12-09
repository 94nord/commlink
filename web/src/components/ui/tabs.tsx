import * as TabsPrimitive from '@radix-ui/react-tabs';
import { cva, type VariantProps } from 'class-variance-authority';
import * as React from 'react';

import { cn } from '@/lib/utils';

/**
 * Two tab looks, because tabs do two different jobs here.
 *
 * `pill` is the compact segmented switch — a couple of options inside a
 * dialog, where the control should read as one small object. `underline` is
 * the full-width strip that heads a column or a page, where the tabs are
 * closer to navigation than to a setting.
 *
 * The variant is set once on the list and reaches the triggers through
 * context, so a list and its triggers cannot drift apart. A trigger may
 * still override it, which is what the type below allows.
 */
const tabsListVariants = cva('inline-flex items-center text-muted-foreground', {
    variants: {
        variant: {
            pill: 'bg-muted h-9 justify-center rounded-lg p-1',
            underline: 'h-auto w-full justify-start rounded-none border-b bg-transparent p-0',
        },
    },
    defaultVariants: {
        variant: 'pill',
    },
});

const tabsTriggerVariants = cva(
    'ring-offset-background focus-visible:ring-ring inline-flex items-center justify-center text-sm font-medium whitespace-nowrap transition-all focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden disabled:pointer-events-none disabled:opacity-50',
    {
        variants: {
            variant: {
                pill: 'data-[state=active]:bg-background data-[state=active]:text-foreground rounded-md px-3 py-1 data-[state=active]:shadow',
                // -mb-px lifts the active underline onto the list's own
                // bottom border, so the two read as one line.
                underline:
                    'hover:text-foreground data-[state=active]:text-foreground data-[state=active]:border-primary -mb-px rounded-none border-b-2 border-transparent px-3 py-2.5 data-[state=active]:bg-transparent data-[state=active]:shadow-none',
            },
        },
        defaultVariants: {
            variant: 'pill',
        },
    },
);

type TabsVariant = NonNullable<VariantProps<typeof tabsListVariants>['variant']>;

const TabsVariantContext = React.createContext<TabsVariant>('pill');

const Tabs = TabsPrimitive.Root;

const TabsList = React.forwardRef<
    React.ElementRef<typeof TabsPrimitive.List>,
    React.ComponentPropsWithoutRef<typeof TabsPrimitive.List> & VariantProps<typeof tabsListVariants>
>(({ className, variant, ...props }, ref) => (
    <TabsVariantContext.Provider value={variant ?? 'pill'}>
        <TabsPrimitive.List ref={ref} className={cn(tabsListVariants({ variant }), className)} {...props} />
    </TabsVariantContext.Provider>
));
TabsList.displayName = TabsPrimitive.List.displayName;

const TabsTrigger = React.forwardRef<
    React.ElementRef<typeof TabsPrimitive.Trigger>,
    React.ComponentPropsWithoutRef<typeof TabsPrimitive.Trigger> & VariantProps<typeof tabsTriggerVariants>
>(({ className, variant, ...props }, ref) => {
    const inherited = React.useContext(TabsVariantContext);

    return <TabsPrimitive.Trigger ref={ref} className={cn(tabsTriggerVariants({ variant: variant ?? inherited }), className)} {...props} />;
});
TabsTrigger.displayName = TabsPrimitive.Trigger.displayName;

const TabsContent = React.forwardRef<React.ElementRef<typeof TabsPrimitive.Content>, React.ComponentPropsWithoutRef<typeof TabsPrimitive.Content>>(
    ({ className, ...props }, ref) => (
        <TabsPrimitive.Content
            ref={ref}
            className={cn(
                'ring-offset-background focus-visible:ring-ring focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden',
                className,
            )}
            {...props}
        />
    ),
);
TabsContent.displayName = TabsPrimitive.Content.displayName;

export { Tabs, TabsContent, TabsList, TabsTrigger };
