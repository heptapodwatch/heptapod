import { Link } from '@/components/link';
import { ChevronDown, SlidersHorizontal, X } from 'lucide-react';
import { Collapsible as CollapsiblePrimitive, Popover } from 'radix-ui';
import {
    createContext,
    useContext,
    useLayoutEffect,
    useRef,
    type RefObject,
    type ComponentProps,
    type ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import {
    SearchCombobox,
    type SearchedSource,
} from '@/components/search-combobox';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useIsMobile } from '@/hooks/use-mobile';
import { Combobox, type ComboboxOption } from '@/components/ui/combobox';
import { SelectTrigger } from '@/components/ui/select';
import { cn } from '@/lib/utils';

/**
 * The list toolbar. It owns the screen's one Clear filters, shown while any filter (search included) differs from its
 * default; `activeCount` counts only the active controls hidden in the mobile collapse. `sort` is the list's Sort
 * (ListSortSelect), beside the Filters button; it shows only while the list is cards, so the bar is a `list` container
 * of the list's width. `menu` holds the filters behind the Filters button (FilterMenu) and their active chips; on the phone
 * that button's sheet takes the bar's filters (`children`) too, in place of the collapse.
 */
export function FilterBar({
    search,
    children,
    segmented,
    actions,
    status,
    sort,
    onSubmit,
    activeCount,
    filtersActive,
    onClearFilters,
    menu,
}: {
    search?: ReactNode;
    children?: ReactNode;
    segmented?: ReactNode;
    actions?: ReactNode;
    status?: ReactNode;
    sort?: ReactNode;
    onSubmit?: ComponentProps<'form'>['onSubmit'];
    activeCount: number;
    filtersActive: boolean;
    onClearFilters: () => void;
    menu?: { controls: ReactNode; chips: ReactNode; activeCount: number };
}) {
    const { t } = useTranslation();
    const mobile = useIsMobile();
    const chipsRef = useRef<HTMLDivElement>(null);
    const menuTriggerRef = useRef<HTMLButtonElement>(null);
    // The chip whose × was used, by position, and how many chips there were: once it is gone, focus moves on.
    const clearedChip = useRef<{ index: number; count: number } | null>(null);
    const chipControls = () =>
        Array.from(
            chipsRef.current?.querySelectorAll<HTMLElement>('button, a') ?? [],
        );
    useLayoutEffect(() => {
        const cleared = clearedChip.current;
        const remaining = chipControls();
        if (cleared === null || remaining.length >= cleared.count) return;
        clearedChip.current = null;
        if (document.activeElement !== document.body) return;
        (
            remaining[Math.min(cleared.index, remaining.length - 1)] ??
            menuTriggerRef.current
        )?.focus();
    });
    // Clear filters and the pending-changes prompt stay outside the mobile collapse, beside the Filters button.
    const outside = filtersActive || Boolean(status) || Boolean(sort);
    const layout =
        'flex min-w-0 flex-col flex-wrap gap-2 md:flex-row md:items-center';
    const clear = filtersActive && (
        <Button
            type="button"
            variant="ghost"
            className="order-2 md:order-none"
            onClick={onClearFilters}
        >
            {t('Clear filters')}
        </Button>
    );
    const statusSlot = status && (
        <div className="order-2 flex min-w-0 items-center gap-2 md:order-none">
            {status}
        </div>
    );
    const searchSlot = search && (
        <div className="w-full md:max-w-xs md:min-w-64 md:flex-1 md:basis-64">
            {search}
        </div>
    );
    // In DOM order where it shows (after the row on the phone), so Tab follows the eye; kept while empty for the focus move.
    const chips = menu && (
        <div
            ref={chipsRef}
            className={
                menu.activeCount > 0
                    ? 'flex w-full flex-wrap gap-2 md:contents'
                    : 'hidden'
            }
            onClickCapture={(event) => {
                const control = (event.target as Element).closest('button, a');
                const controls = chipControls();
                const index = controls.indexOf(control as HTMLElement);
                if (index >= 0) {
                    clearedChip.current = { index, count: controls.length };
                }
            }}
        >
            {menu.chips}
        </div>
    );
    const controls = menu ? (
        <>
            {searchSlot}
            {!mobile && children}
            <div className="flex flex-wrap items-center gap-2 md:contents">
                <FilterMenu
                    triggerRef={menuTriggerRef}
                    sheet={mobile}
                    activeCount={
                        mobile
                            ? activeCount + menu.activeCount
                            : menu.activeCount
                    }
                >
                    {mobile && children}
                    {menu.controls}
                </FilterMenu>
                {!mobile && chips}
                {segmented && (
                    <div className="min-w-0 md:shrink-0">{segmented}</div>
                )}
                {actions && (
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        {actions}
                    </div>
                )}
                {sort}
                {clear}
                {statusSlot}
            </div>
            {mobile && chips}
        </>
    ) : (
        <>
            {searchSlot}
            <div
                className={
                    outside
                        ? 'flex flex-wrap items-center gap-2 md:contents'
                        : 'contents'
                }
            >
                <CollapsiblePrimitive.Root
                    data-slot="collapsible"
                    className={outside ? 'contents' : 'min-w-0 md:contents'}
                >
                    <CollapsiblePrimitive.Trigger
                        data-slot="collapsible-trigger"
                        asChild
                    >
                        <Button variant="outline" className="group md:hidden">
                            <SlidersHorizontal aria-hidden="true" />
                            {activeCount > 0
                                ? t('Filter · :count', { count: activeCount })
                                : t('Filters')}
                            <ChevronDown
                                aria-hidden="true"
                                className="group-data-[state=open]:rotate-180"
                            />
                        </Button>
                    </CollapsiblePrimitive.Trigger>
                    <CollapsiblePrimitive.Content
                        data-slot="collapsible-content"
                        forceMount
                        className={`${outside ? 'order-3 w-full md:order-none ' : ''}pt-2 data-[state=closed]:hidden md:contents md:pt-0 md:data-[state=closed]:contents`}
                    >
                        <div className={`${layout} md:contents`}>
                            {children}
                            {segmented && (
                                <div className="min-w-0 md:shrink-0">
                                    {segmented}
                                </div>
                            )}
                            {actions && (
                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    {actions}
                                </div>
                            )}
                        </div>
                    </CollapsiblePrimitive.Content>
                </CollapsiblePrimitive.Root>
                {sort}
                {clear}
                {statusSlot}
            </div>
        </>
    );
    return onSubmit ? (
        <form
            noValidate
            onSubmit={onSubmit}
            className={cn(layout, '@container/list')}
        >
            {controls}
        </form>
    ) : (
        <div className={cn(layout, '@container/list')}>{controls}</div>
    );
}

/** Inside FilterMenu the controls stack at full width, each under its visible label. */
const FilterStack = createContext(false);

export function useFilterStacked() {
    return useContext(FilterStack);
}

/** The Filters button with the list's secondary filters: a popover from md, a bottom sheet on the phone. */
function FilterMenu({
    triggerRef,
    sheet,
    activeCount,
    children,
}: {
    triggerRef: RefObject<HTMLButtonElement | null>;
    sheet: boolean;
    activeCount: number;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const label = t('Filters');
    const trigger = (
        <Button ref={triggerRef} type="button" variant="outline">
            <SlidersHorizontal aria-hidden="true" />
            {activeCount > 0
                ? t('Filter · :count', { count: activeCount })
                : label}
        </Button>
    );
    const body = (
        <FilterStack.Provider value={true}>
            <div className="flex flex-col gap-3">{children}</div>
        </FilterStack.Provider>
    );
    return sheet ? (
        <Sheet>
            <SheetTrigger asChild>{trigger}</SheetTrigger>
            {/* Live filters, not a record form: no SheetForm, nothing to save (named in check-ui-primitives). */}
            <SheetContent
                side="bottom"
                aria-describedby={undefined}
                className="max-h-dvh"
            >
                <SheetHeader>
                    <SheetTitle>{label}</SheetTitle>
                </SheetHeader>
                {/* Only the filters scroll; the title and Close stay in view on a short screen. */}
                <div className="min-h-0 overflow-y-auto px-4 pb-6">{body}</div>
            </SheetContent>
        </Sheet>
    ) : (
        <Popover.Root>
            <Popover.Trigger asChild>{trigger}</Popover.Trigger>
            <Popover.Portal>
                <Popover.Content
                    aria-label={label}
                    align="start"
                    sideOffset={4}
                    collisionPadding={8}
                    className="z-50 w-72 max-w-[calc(100vw-1rem)] origin-(--radix-popover-content-transform-origin) motion-pop rounded-lg border bg-popover p-3 text-popover-foreground shadow-overlay"
                >
                    {body}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

/** Trigger look of a filter control: muted at its default; foreground on the filled secondary surface while it filters. */
function filterTriggerClass(active: boolean, stacked: boolean) {
    return cn(
        stacked ? 'w-full' : 'w-full md:w-40',
        active
            ? 'border-border-strong bg-secondary pr-10 text-foreground sm:pr-8 [&>svg:last-child]:hidden'
            : 'text-muted-foreground',
    );
}

/** The × inside an active filter control: its own button, so it resets only that filter and never opens the menu. */
type FilterClearAction =
    | { onClear: () => void; clearHref?: never }
    | { clearHref: string; onClear?: never };

function FilterClearButton({
    label,
    onClear,
    clearHref,
}: { label: string } & FilterClearAction) {
    const { t } = useTranslation();
    const name = t('Clear :label filter', { label });
    const props = {
        'aria-label': name,
        className:
            'absolute inset-y-0 right-0 flex w-10 cursor-pointer items-center justify-center rounded-r-md text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:w-8',
        children: <X className="size-4" />,
    };
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                {clearHref !== undefined ? (
                    <Link
                        {...props}
                        href={clearHref}
                        preserveScroll
                        preserveState
                    />
                ) : (
                    <button {...props} type="button" onClick={onClear} />
                )}
            </TooltipTrigger>
            <TooltipContent>{name}</TooltipContent>
        </Tooltip>
    );
}

export function FilterChip({
    label,
    value = label,
    ...clear
}: { label: string; value?: ReactNode } & FilterClearAction) {
    return (
        <div
            className="relative max-w-full min-w-0"
            role="group"
            aria-label={value === label ? undefined : label}
        >
            <span className="flex min-h-10 items-center rounded-md border border-border-strong bg-secondary py-1 pr-11 pl-3 text-cell [overflow-wrap:anywhere] text-foreground sm:min-h-8 sm:pr-9">
                {value}
            </span>
            <FilterClearButton label={label} {...clear} />
        </div>
    );
}

/**
 * Toolbar filter over growable data: FilterSelectTrigger look, searchable Combobox inside. `onClear` is set only while the
 * filter differs from its default; the control then shows its active style and the × that resets it.
 */
export function FilterCombobox({
    id,
    ariaLabel,
    options,
    search,
    leadingOptions,
    value,
    onValueChange,
    onClear,
    notice,
    disabled,
    describedBy,
}: Pick<ComponentProps<typeof Combobox>, 'disabled' | 'describedBy'> & {
    id?: string;
    ariaLabel: string;
    options: ComboboxOption[];
    /** Searches these entities on the server; `leadingOptions` then holds the fixed choices ("All clients"). */
    search?: SearchedSource;
    leadingOptions?: ComboboxOption[];
    value: string;
    onValueChange: (value: string) => void;
    onClear: (() => void) | null;
    notice?: string;
}) {
    const stacked = useFilterStacked();
    const shared = {
        id,
        value,
        onValueChange,
        triggerClassName: filterTriggerClass(onClear !== null, stacked),
        ariaLabel,
        notice,
        disabled,
        describedBy,
    };
    return (
        <div
            className={cn('relative w-full', !stacked && 'md:w-40 md:shrink-0')}
            role="group"
            aria-label={ariaLabel}
        >
            {search ? (
                <SearchCombobox
                    {...shared}
                    kind={search.kind}
                    scope={search.scope}
                    leadingOptions={leadingOptions}
                />
            ) : (
                <Combobox {...shared} options={options} />
            )}
            {onClear && (
                <FilterClearButton label={ariaLabel} onClear={onClear} />
            )}
        </div>
    );
}

/** Select trigger for fixed toolbar filters; `onClear` as on FilterCombobox. */
export function FilterSelectTrigger({
    onClear,
    ...props
}: Omit<ComponentProps<typeof SelectTrigger>, 'className'> & {
    'aria-label': string;
    onClear: (() => void) | null;
}) {
    const stacked = useFilterStacked();
    return (
        <div
            className={cn('relative w-full', !stacked && 'md:w-40 md:shrink-0')}
        >
            <SelectTrigger
                {...props}
                className={filterTriggerClass(onClear !== null, stacked)}
            />
            {onClear && (
                <FilterClearButton
                    label={props['aria-label']}
                    onClear={onClear}
                />
            )}
        </div>
    );
}
