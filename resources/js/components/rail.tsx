import { ChevronsUpDown } from 'lucide-react';
import {
    createContext,
    useContext,
    useRef,
    useState,
    type ComponentProps,
    type PropsWithChildren,
    type ReactNode,
} from 'react';
import { Link } from '@/components/link';
import {
    ContentWidthProvider,
    PageContainer,
    useContentWidth,
} from '@/components/page-container';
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
 * The list's box: 248 px wide, bleeding 8 px into the page padding on each side (the menu items' own inset), and 40 px
 * from the page. The layout below uses these numbers, so the width the page column is given (useContentWidth) is the
 * width of its `@container/content` box. The page keeps at least 640 px beside the list, or the rail turns compact.
 */
const railList = { width: 248, bleed: 8, gap: 40 };
const railListWidth = railList.width - 2 * railList.bleed + railList.gap;
const railListMinWidth = railListWidth + 640;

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
 * (the site row) and named groups. Without room for the list beside the page (the content width) the same entries
 * open from a section picker that names the current entry (a site) or show as tabs (System, Settings).
 */
export function Rail(props: ComponentProps<typeof RailFrame>) {
    return (
        <PageContainer>
            <RailFrame {...props} />
        </PageContainer>
    );
}

function RailFrame({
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
    const width = useContentWidth();
    const wide = width === null || width >= railListMinWidth;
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
        <div
            className={cn(
                'flex flex-col gap-6',
                wide && 'flex-row items-start',
            )}
            style={wide ? { columnGap: railList.gap } : undefined}
        >
            {wide ? (
                <div
                    className="shrink-0"
                    style={{
                        width: railList.width,
                        marginInline: -railList.bleed,
                    }}
                >
                    {navigation}
                </div>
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

            {/* The page's own content container: the room left beside the list. */}
            <div className="@container/content min-w-0 flex-1 space-y-6">
                <ContentWidthProvider
                    value={
                        width === null || !wide ? width : width - railListWidth
                    }
                >
                    {children}
                </ContentWidthProvider>
            </div>
        </div>
    );
}
