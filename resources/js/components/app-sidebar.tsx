import { usePage } from '@inertiajs/react';
import { Keyboard, PanelLeftClose, PanelLeftOpen } from 'lucide-react';
import { CommandPaletteTrigger } from '@/components/command-palette';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from 'react-i18next';
import { BrandLink } from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { RunAnnouncer } from '@/components/sidebar-status';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarSeparator,
    useSidebar,
} from '@/components/ui/sidebar';
import {
    appSidebarNavigation,
    sidebarGroups,
    visibleNavigation,
} from '@/lib/navigation';
import { Fragment } from 'react';

function SidebarCollapseButton({
    tooltipSide,
}: {
    tooltipSide: 'right' | 'bottom';
}) {
    const { t } = useTranslation();
    const { state, toggleSidebar } = useSidebar();
    const collapsed = state === 'collapsed';
    const label = t(collapsed ? 'Expand sidebar' : 'Collapse sidebar');
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    data-sidebar="collapse-toggle"
                    aria-label={label}
                    onClick={toggleSidebar}
                    className="rounded-md text-muted-foreground hover:text-sidebar-accent-foreground"
                >
                    {collapsed ? (
                        <PanelLeftOpen aria-hidden />
                    ) : (
                        <PanelLeftClose aria-hidden />
                    )}
                </Button>
            </TooltipTrigger>
            <TooltipContent side={tooltipSide} align="center">
                {label} <Kbd>⌘B</Kbd>
            </TooltipContent>
        </Tooltip>
    );
}

export function AppSidebar({
    onOpenSearch,
    onOpenShortcuts,
}: {
    onOpenSearch: (trigger: HTMLButtonElement) => void;
    onOpenShortcuts: () => void;
}) {
    const { t } = useTranslation();
    const { setOpenMobile, state, isMobile } = useSidebar();
    const { props } = usePage();
    const collapsed = !isMobile && state === 'collapsed';
    // No entry has a number: the Heptapod mark is the one live marker (BrandLink).
    const items = visibleNavigation(props.auth)
        .filter((item) => appSidebarNavigation.includes(item))
        .map((item) => ({ ...item, title: t(item.title) }));
    const groups = sidebarGroups
        .map((group) => items.filter((item) => item.group === group))
        .filter((group) => group.length > 0);
    return (
        <Sidebar
            collapsible="icon"
            variant="sidebar"
            // Expanded: left tracks the centred shell and ::before carries bg-sidebar to the left viewport edge.
            // Collapsed: pins flush to left-0 as a 3rem icon rail; border-r is the single consistent 1px hairline.
            className="left-[max(0px,calc((100%-var(--shell-width))/2))] group-data-[collapsible=icon]:left-0 before:absolute before:inset-y-0 before:right-full before:w-screen before:bg-sidebar"
        >
            {/* The brand and search are the desktop banner; in the phone drawer the header clears the Close button. */}
            <header>
                <SidebarHeader
                    className={
                        isMobile
                            ? 'pr-12'
                            : 'group-data-[collapsible=icon]:gap-1'
                    }
                >
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <div className="flex items-center gap-1 group-data-[collapsible=icon]:flex-col">
                                <SidebarMenuButton
                                    size="lg"
                                    asChild
                                    // The lockup's p descender, hover step-apart and glow extend past the button box.
                                    className="min-w-0 flex-1 overflow-visible group-data-[collapsible=icon]:flex-none group-data-[collapsible=icon]:justify-center [&>span:last-child]:overflow-visible"
                                >
                                    <BrandLink
                                        markOnly={
                                            !isMobile && state !== 'expanded'
                                        }
                                    />
                                </SidebarMenuButton>
                                {/* Keyboard shortcuts do not apply on touch; the collapsed rail keeps the logo mark and toggle. */}
                                {!isMobile && (
                                    <div className="flex shrink-0 items-center gap-0.5 group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:gap-1">
                                        <Tooltip>
                                            <TooltipTrigger asChild>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="text-muted-foreground group-data-[collapsible=icon]:hidden hover:bg-transparent hover:text-foreground active:bg-transparent dark:hover:bg-transparent"
                                                    aria-label={t(
                                                        'Keyboard shortcuts',
                                                    )}
                                                    aria-haspopup="dialog"
                                                    onClick={onOpenShortcuts}
                                                >
                                                    <Keyboard aria-hidden />
                                                </Button>
                                            </TooltipTrigger>
                                            <TooltipContent side="bottom">
                                                {t('Keyboard shortcuts')}{' '}
                                                <Kbd>?</Kbd>
                                            </TooltipContent>
                                        </Tooltip>
                                        <SidebarCollapseButton
                                            tooltipSide={
                                                collapsed ? 'right' : 'bottom'
                                            }
                                        />
                                    </div>
                                )}
                            </div>
                        </SidebarMenuItem>
                    </SidebarMenu>
                    {props.auth.user && (
                        <CommandPaletteTrigger
                            collapsed={collapsed}
                            onClick={(trigger) => {
                                setOpenMobile(false);
                                onOpenSearch(trigger);
                            }}
                        />
                    )}
                </SidebarHeader>
            </header>
            <SidebarSeparator className="hidden group-data-[collapsible=icon]:block" />
            {/* The one landmark of the main navigation: every group, Settings and the user. */}
            <nav
                aria-label={t('Main')}
                className="flex min-h-0 flex-1 flex-col"
            >
                <SidebarContent>
                    {groups.map((group, index) => (
                        <Fragment key={group[0]!.group}>
                            {index > 0 && (
                                <>
                                    <SidebarSeparator className="hidden group-data-[collapsible=icon]:block" />
                                    <div className="mx-4 border-t border-border-soft group-data-[collapsible=icon]:hidden" />
                                </>
                            )}
                            <NavMain items={group} />
                        </Fragment>
                    ))}
                </SidebarContent>
                <SidebarFooter>
                    <RunAnnouncer />
                    <NavMain
                        className="p-0"
                        items={items.filter((item) => item.group === 'Footer')}
                    />
                    <NavUser />
                </SidebarFooter>
            </nav>
        </Sidebar>
    );
}
