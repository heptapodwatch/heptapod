import { ChevronsUpDown } from 'lucide-react';
import {
    createContext,
    useContext,
    useRef,
    useLayoutEffect,
    useState,
    type ComponentProps,
    type PropsWithChildren,
    type ReactNode,
} from 'react';
import { Link } from '@/components/link';
import { PageContainer } from '@/components/page-container';
import { SectionTabs } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';

/**
 * The list needs its 248 px, the 40 px gap and the page's 48 px padding beside a 640 px column for the page; a narrower
 * content area (the expanded sidebar on a laptop) gets the picker or tabs instead.
 */
const railListMinWidth = 248 + 40 + 48 + 640;

/**
 * Whether the content area beside the main sidebar has room for the list, measured on the rail's PageContainer (its width
 * never depends on the rail). Unmeasured (tests, server: no layout) the rail renders its wide form.
 */
function useRoomForList(): [(element: HTMLDivElement | null) => void, boolean] {
    const [element, setElement] = useState<HTMLDivElement | null>(null);
    const [wide, setWide] = useState(true);
    useLayoutEffect(() => {
        if (!element) return;
        const measure = () => {
            if (element.clientWidth > 0)
                setWide(element.clientWidth >= railListMinWidth);
        };
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, [element]);
    return [setElement, wide];
}

export type RailEntry = {
    key: string;
    href: string;
    label: ReactNode;
    /** The leading mark of a watched thing: a check's status mark, the site's avatar. A page entry has none. */
    mark?: ReactNode;
    /** A second line under the label (a check's short state). */
    detail?: ReactNode;
    active: boolean;
    muted?: boolean;
    /** One control beside the entry (the site's external link). */
    action?: ReactNode;
};

export type RailGroup = {
    key: string;
    label?: ReactNode;
    entries: RailEntry[];
};

/** The rail's first entry, set apart from the groups below it (the site row). */
export type RailHead = {
    label?: ReactNode;
    entry: RailEntry;
    note?: ReactNode;
};

/** Inside the drawer a rail link closes it, saying whether it navigates away; set by Rail, read by RailLink. */
const DrawerContext = createContext<((navigates: boolean) => void) | null>(
    null,
);

/**
 * The new page's heading takes focus after a drawer visit: the drawer and its trigger belonged to the old page. After a
 * visit from the wide rail it does so only when the focus was lost (a layout that remounts with the page); a persistent
 * layout keeps it on the rail link.
 */
function focusHeading(onlyIfLost = false): void {
    requestAnimationFrame(() => {
        const focused = document.activeElement;
        if (onlyIfLost && focused !== null && focused !== document.body) return;
        const heading = document.querySelector<HTMLElement>(
            '[data-page-header] h1',
        );
        if (!heading) return;
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
    });
}

/**
 * A link to a rail entry. In the drawer the current entry only closes it (focus returns to the picker); another entry
 * closes it and, once that visit has succeeded, focuses the new page's heading.
 */
export function RailLink({
    active,
    ...props
}: ComponentProps<typeof Link> & { active: boolean }) {
    const closeDrawer = useContext(DrawerContext);
    return (
        <Link
            aria-current={active ? 'page' : undefined}
            {...props}
            {...(closeDrawer
                ? {
                      onClick: (event: { preventDefault: () => void }) => {
                          if (active) event.preventDefault();
                          closeDrawer(!active);
                      },
                      onSuccess: active ? undefined : () => focusHeading(),
                  }
                : { onSuccess: () => focusHeading(true) })}
        />
    );
}

function RailItem({ entry }: { entry: RailEntry }) {
    return (
        <SidebarMenuItem>
            {/* An entry with a second line (a check's short state) is the rail's named height exception. */}
            <SidebarMenuButton
                asChild
                isActive={entry.active}
                className={cn(
                    entry.detail !== undefined &&
                        'h-auto items-start gap-2.5 py-1.5 leading-normal',
                    entry.muted && 'text-muted-foreground',
                )}
            >
                <RailLink href={entry.href} active={entry.active}>
                    {entry.mark}
                    {entry.detail === undefined ? (
                        <span>{entry.label}</span>
                    ) : (
                        <span className="min-w-0 flex-1 space-y-0.5">
                            <span className="block truncate text-cell leading-tight">
                                {entry.label}
                            </span>
                            <span className="block truncate text-xs leading-tight text-muted-foreground tabular-nums">
                                {entry.detail}
                            </span>
                        </span>
                    )}
                </RailLink>
            </SidebarMenuButton>
            {entry.action}
        </SidebarMenuItem>
    );
}

/**
 * The second level of a site, System and Settings (heptapod-ui-rules Rail): one width and one gap to the content, a head
 * (the site row) and named groups. Without room for the list beside the page (useRoomForList) the same entries open
 * from a section picker that names the current entry (a site) or show as tabs (System, Settings).
 */
export function Rail({
    label,
    head,
    groups,
    phone = 'picker',
    phoneHead,
    pickerBadge,
    pickerFallback,
    children,
}: PropsWithChildren<{
    /** The navigation's name, e.g. "Site sections". */
    label: string;
    head?: RailHead;
    groups: RailGroup[];
    /** Without room for the list: a section picker (a site, whose entries are many and two lines high) or tabs (System, Settings). */
    phone?: 'picker' | 'tabs';
    /** Above the picker (the site's identity). */
    phoneHead?: ReactNode;
    /** Beside the picker's chevron (the site's attention count). */
    pickerBadge?: ReactNode;
    /** What the picker names while no entry is current; the rail's label otherwise. */
    pickerFallback?: ReactNode;
}>) {
    const [drawerOpen, setDrawerOpen] = useState(false);
    // One navigation in the page at a time: a hidden second copy would give every entry two links with one name.
    const [containerRef, wide] = useRoomForList();
    // A drawer link to another page: the layout stays mounted across the visit, so the closing drawer must not hand
    // focus back to its trigger; the new page's heading takes it (focusHeading).
    const navigatingAway = useRef(false);
    const visibleGroups = groups.filter((group) => group.entries.length > 0);
    // The picker names the active entry. On the head's own page, or a page outside every entry, it names the rail: the
    // head already shows above the picker (phoneHead).
    const entries = visibleGroups.flatMap((group) => group.entries);
    const current = entries.find((entry) => entry.active);
    const navigation = (
        <nav aria-label={label} className="space-y-1">
            {head && (
                <SidebarGroup className="mb-3 border-b border-border-soft py-0 pb-3">
                    {head.label !== undefined && (
                        <SidebarGroupLabel>{head.label}</SidebarGroupLabel>
                    )}
                    <SidebarMenu className="font-medium">
                        <RailItem entry={head.entry} />
                    </SidebarMenu>
                    {head.note}
                </SidebarGroup>
            )}
            {visibleGroups.map((group) => (
                <SidebarGroup key={group.key} className="py-0 pb-3">
                    {group.label !== undefined && (
                        <SidebarGroupLabel>{group.label}</SidebarGroupLabel>
                    )}
                    <SidebarMenu>
                        {group.entries.map((entry) => (
                            <RailItem key={entry.key} entry={entry} />
                        ))}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </nav>
    );

    return (
        <PageContainer
            ref={containerRef}
            className={cn(wide && 'flex-row items-start gap-10')}
        >
            {wide ? (
                <div className="-mx-2 w-[248px] shrink-0">{navigation}</div>
            ) : (
                <div className="space-y-3">
                    {phoneHead}
                    {phone === 'tabs' ? (
                        <SectionTabs
                            label={label}
                            value={current?.key ?? ''}
                            items={entries.map((entry) => ({
                                value: entry.key,
                                href: entry.href,
                                label: (
                                    <>
                                        {entry.mark}
                                        {entry.label}
                                    </>
                                ),
                            }))}
                        />
                    ) : (
                        <>
                            {/* The section drawer: navigation, not a form, so not a SheetForm (named in check-ui-primitives). */}
                            <Sheet
                                open={drawerOpen}
                                onOpenChange={setDrawerOpen}
                            >
                                {/* The trigger gets focus back when the drawer closes without leaving the page. */}
                                <SheetTrigger asChild>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="w-full justify-between px-3"
                                    >
                                        <span className="flex min-w-0 items-center gap-2">
                                            {/* The picker names the rail for screen readers whatever it shows: an entry or the site. */}
                                            {(current ||
                                                pickerFallback !==
                                                    undefined) && (
                                                <span className="sr-only">
                                                    {label}:
                                                </span>
                                            )}
                                            {current?.mark}
                                            <span className="truncate">
                                                {current?.label ??
                                                    pickerFallback ??
                                                    label}
                                            </span>
                                            {current?.detail !== undefined && (
                                                <span className="truncate text-xs text-muted-foreground tabular-nums">
                                                    · {current.detail}
                                                </span>
                                            )}
                                        </span>
                                        <span className="flex shrink-0 items-center gap-1.5 text-xs text-muted-foreground">
                                            {pickerBadge}
                                            <ChevronsUpDown
                                                aria-hidden
                                                className="size-4"
                                            />
                                        </span>
                                    </Button>
                                </SheetTrigger>
                                <SheetContent
                                    side="left"
                                    // pt-14 keeps the first row clear of the Close button in the corner.
                                    className="w-[300px] overflow-y-auto p-4 pt-14 sm:w-[320px]"
                                    aria-describedby={undefined}
                                    onCloseAutoFocus={(event) => {
                                        if (!navigatingAway.current) return;
                                        navigatingAway.current = false;
                                        event.preventDefault();
                                    }}
                                >
                                    <SheetHeader className="sr-only">
                                        <SheetTitle>{label}</SheetTitle>
                                    </SheetHeader>
                                    <DrawerContext.Provider
                                        value={(navigates) => {
                                            navigatingAway.current = navigates;
                                            setDrawerOpen(false);
                                        }}
                                    >
                                        {navigation}
                                    </DrawerContext.Provider>
                                </SheetContent>
                            </Sheet>
                        </>
                    )}
                </div>
            )}

            <div className="min-w-0 flex-1 space-y-6">{children}</div>
        </PageContainer>
    );
}
