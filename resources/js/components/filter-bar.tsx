import { Link } from '@/components/link';
import { ChevronDown, SlidersHorizontal, X } from 'lucide-react';
import { Collapsible as CollapsiblePrimitive, Popover } from 'radix-ui';
import {
    createContext,
    useCallback,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
    type RefObject,
    type ComponentProps,
    type ReactElement,
    type ReactNode,
} from 'react';
import { flushSync } from 'react-dom';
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
import { useWidthProbe } from '@/hooks/use-element-width';
import { useIsMobile } from '@/hooks/use-mobile';
import { Combobox, type ComboboxOption } from '@/components/ui/combobox';
import { SelectTrigger } from '@/components/ui/select';
import { cn } from '@/lib/utils';

/**
 * The list toolbar. It owns the screen's one Clear filters, shown while any filter (search included) differs from its
 * default; `activeCount` counts only the active controls hidden in the folded bar. `sort` is the list's Sort
 * (ListSortSelect), beside the Filters button; it shows only while the list is cards, so the bar is a `list` container
 * of the list's width. `menu` holds the filters behind the Filters button (FilterMenu) and their active chips.
 *
 * The bar lays its controls out in one row while they fit at the bar's own width (useFitsInRow), never by the viewport.
 * When they do not, it folds: the bar's filters (`children`) move behind the Filters button (into the menu, or into the
 * collapse of a list without one). The Filters menu is a popover, and a bottom sheet on the phone.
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
    const [barRef, inRow, widthProbe] = useFitsInRow();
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
    // Clear filters and the pending-changes prompt stay outside the folded collapse, beside the Filters button.
    const outside = filtersActive || Boolean(status) || Boolean(sort);
    const column = 'flex min-w-0 flex-col flex-wrap gap-2';
    const layout = inRow
        ? 'flex min-w-0 flex-row flex-wrap items-center gap-2'
        : column;
    const clear = filtersActive && (
        <Button
            type="button"
            variant="ghost"
            className={cn(!inRow && 'order-2')}
            onClick={onClearFilters}
        >
            {t('Clear filters')}
        </Button>
    );
    const statusSlot = status && (
        <div
            className={cn(
                'flex min-w-0 items-center gap-2',
                !inRow && 'order-2',
            )}
        >
            {status}
        </div>
    );
    const searchSlot = search && (
        <div className={inRow ? 'max-w-xs min-w-64 flex-1 basis-64' : 'w-full'}>
            {search}
        </div>
    );
    const segmentedSlot = segmented && (
        <div className={cn('min-w-0', inRow && 'shrink-0')}>{segmented}</div>
    );
    // In DOM order where it shows (after the row while folded), so Tab follows the eye; kept while empty for the focus move.
    const chips = menu && (
        <div
            ref={chipsRef}
            data-filter-chips
            className={
                menu.activeCount === 0
                    ? 'hidden'
                    : inRow
                      ? 'contents'
                      : 'flex w-full flex-wrap gap-2'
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
            {inRow && children}
            <div
                className={
                    inRow ? 'contents' : 'flex flex-wrap items-center gap-2'
                }
            >
                <FilterMenu
                    triggerRef={menuTriggerRef}
                    sheet={mobile}
                    activeCount={
                        inRow
                            ? menu.activeCount
                            : activeCount + menu.activeCount
                    }
                >
                    {!inRow && children}
                    {menu.controls}
                </FilterMenu>
                {inRow && chips}
                {segmentedSlot}
                {actions && (
                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                        {actions}
                    </div>
                )}
                {sort}
                {clear}
                {statusSlot}
            </div>
            {!inRow && chips}
        </>
    ) : (
        <>
            {searchSlot}
            <div
                className={
                    !inRow && outside
                        ? 'flex flex-wrap items-center gap-2'
                        : 'contents'
                }
            >
                <CollapsiblePrimitive.Root
                    data-slot="collapsible"
                    className={inRow || outside ? 'contents' : 'min-w-0'}
                >
                    <CollapsiblePrimitive.Trigger
                        data-slot="collapsible-trigger"
                        asChild
                    >
                        <Button
                            variant="outline"
                            className={cn('group', inRow && 'hidden')}
                        >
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
                        className={
                            inRow
                                ? 'contents data-[state=closed]:contents'
                                : cn(
                                      outside && 'order-3 w-full',
                                      'pt-2 data-[state=closed]:hidden',
                                  )
                        }
                    >
                        <div className={inRow ? 'contents' : column}>
                            {children}
                            {segmentedSlot}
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
    return (
        <FilterRow.Provider value={inRow}>
            {onSubmit ? (
                <form
                    ref={barRef}
                    noValidate
                    onSubmit={onSubmit}
                    className={cn(layout, '@container/list relative')}
                >
                    {widthProbe}
                    {controls}
                </form>
            ) : (
                <div
                    ref={barRef}
                    className={cn(layout, '@container/list relative')}
                >
                    {widthProbe}
                    {controls}
                </div>
            )}
        </FilterRow.Provider>
    );
}

/** The flex items of a row, through `display: contents` wrappers, without the active chips. */
function rowItems(element: Element): Element[] {
    return Array.from(element.children).flatMap((child) => {
        if (
            child instanceof HTMLElement &&
            ('filterChips' in child.dataset || 'widthProbe' in child.dataset)
        )
            return [];
        return getComputedStyle(child).display === 'contents'
            ? rowItems(child)
            : [child];
    });
}

/**
 * Whether the bar's controls, chips aside, need more than one row: the sum of their widths and gaps. A growing control
 * (the search) counts at its minimum width; chips wrap freely and never fold the bar.
 */
function overflows(bar: HTMLElement): boolean {
    const gap = parseFloat(getComputedStyle(bar).columnGap) || 0;
    const widths = rowItems(bar).flatMap((item) => {
        const width = item.getBoundingClientRect().width;
        if (width === 0) return [];
        const style = getComputedStyle(item);
        return [
            parseFloat(style.flexGrow) > 0
                ? parseFloat(style.minWidth) || width
                : width,
        ];
    });
    const needed =
        widths.reduce((sum, width) => sum + width, 0) +
        gap * Math.max(0, widths.length - 1);
    return needed > bar.clientWidth + 0.5;
}

/** Whether focus is in the bar or its open Filters menu: a try at the row would move the focused control. */
function holdsFocus(bar: HTMLElement): boolean {
    const focused = document.activeElement;
    return (
        focused !== null &&
        focused !== document.body &&
        (bar.contains(focused) ||
            focused.closest('[data-filter-menu]') !== null)
    );
}

/**
 * Whether the bar's controls fit in one row at its own width. It lays them out in a row and folds when they overflow.
 * A folded bar tries the row again when it gets wider than where it folded, and after every render it did not cause
 * itself (a cleared filter's button or a status that went away may have freed the room), unless focus is in the bar.
 * Every try runs before paint (layout effect, flushed frame), so an overflowing row never shows. Unmeasured (tests,
 * server: no layout) the bar stays in its row.
 */
function useFitsInRow(): [
    (element: HTMLElement | null) => void,
    boolean,
    ReactElement,
] {
    const [element, setElement] = useState<HTMLElement | null>(null);
    const [fits, setFitsState] = useState(true);
    const fitsNow = useRef(fits);
    const foldedAt = useRef(0);
    const retrying = useRef(false);
    // Set when this hook changed `fits`: the render that follows is its own, not new content.
    const ownRender = useRef(false);
    const setFits = useCallback((next: boolean) => {
        ownRender.current = true;
        setFitsState(next);
    }, []);
    const check = useCallback(() => {
        if (!element || element.clientWidth === 0) return;
        if (!fitsNow.current) {
            if (element.clientWidth > foldedAt.current) setFits(true);
        } else if (overflows(element)) {
            foldedAt.current = element.clientWidth;
            setFits(false);
            // A row can overflow while the page is still settling (a control not yet at its final width). Try it once more
            // on the next frame, still before paint; if it overflows again, the bar stays folded.
            if (!retrying.current) {
                retrying.current = true;
                requestAnimationFrame(() => {
                    flushSync(() => setFits(true));
                    retrying.current = false;
                });
            }
        }
    }, [element, setFits]);
    useLayoutEffect(() => {
        fitsNow.current = fits;
        const own = ownRender.current;
        ownRender.current = false;
        if (!fits && !own && element && !holdsFocus(element)) {
            setFits(true);
            return;
        }
        check();
    });
    // The bar's width, not its height: a fold changes the bar's height, which an observer of the bar itself would see
    // as a resize inside its own callback (a "ResizeObserver loop").
    const [probe, width] = useWidthProbe();
    useLayoutEffect(check, [width, check]);
    return [setElement, fits, probe];
}

/** Whether the bar shows its controls in one row (FilterBar); outside a bar, controls take the full width. */
const FilterRow = createContext(false);

/** A bar control's width: a fixed 10rem in the bar's row, the full width when folded or stacked in the menu. */
function useFilterControlInRow() {
    const inRow = useContext(FilterRow);
    const stacked = useContext(FilterStack);
    return inRow && !stacked;
}

export function useFilterInRow() {
    return useContext(FilterRow);
}

/** Inside FilterMenu the controls stack at full width, each under its visible label. */
const FilterStack = createContext(false);

export function useFilterStacked() {
    return useContext(FilterStack);
}

/** The Filters button with the list's secondary filters (and the bar's, while folded): a popover, a bottom sheet on the phone. */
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
                data-filter-menu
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
                    data-filter-menu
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
function filterTriggerClass(active: boolean, inRow: boolean) {
    return cn(
        inRow ? 'w-40' : 'w-full',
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
    const inRow = useFilterControlInRow();
    const shared = {
        id,
        value,
        onValueChange,
        triggerClassName: filterTriggerClass(onClear !== null, inRow),
        ariaLabel,
        notice,
        disabled,
        describedBy,
    };
    return (
        <div
            className={cn('relative', inRow ? 'w-40 shrink-0' : 'w-full')}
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
    const inRow = useFilterControlInRow();
    return (
        <div className={cn('relative', inRow ? 'w-40 shrink-0' : 'w-full')}>
            <SelectTrigger
                {...props}
                className={filterTriggerClass(onClear !== null, inRow)}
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
