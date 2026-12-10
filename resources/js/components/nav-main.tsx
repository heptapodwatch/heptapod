import { Link } from '@/components/link';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    SidebarGroup,
    SidebarGroupContent,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import {
    activeNavigationEntry,
    appSidebarNavigation,
    type NavigationEntry,
} from '@/lib/navigation';
import { useFormat } from '@/hooks/use-format';

/** One group of the main navigation; the sidebar's one `nav` landmark (AppSidebar) holds every group. */
export function NavMain({
    items,
    title,
    className,
}: {
    items: (NavigationEntry & { disabled?: boolean; count?: number })[];
    title?: string;
    className?: string;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const { currentUrl } = useCurrentUrl();
    // Resolve among app-sidebar entries only: every /settings/* page except the Operations ones activates Settings.
    const active = activeNavigationEntry(appSidebarNavigation, currentUrl);
    const { setOpenMobile } = useSidebar();
    const labelId = useId();
    return (
        <SidebarGroup className={className}>
            {title && (
                <SidebarGroupLabel id={labelId}>{title}</SidebarGroupLabel>
            )}
            <SidebarGroupContent>
                <div
                    role={title ? 'group' : undefined}
                    aria-labelledby={title ? labelId : undefined}
                >
                    <SidebarMenu>
                        {items.map((item) => (
                            <SidebarMenuItem key={item.title}>
                                {item.disabled ? (
                                    <Tooltip>
                                        <TooltipTrigger asChild>
                                            <span className="block">
                                                <SidebarMenuButton
                                                    className="min-h-10 text-muted-foreground sm:min-h-0"
                                                    aria-disabled="true"
                                                >
                                                    {item.icon && (
                                                        <item.icon
                                                            aria-hidden
                                                        />
                                                    )}
                                                    <span>{item.title}</span>
                                                </SidebarMenuButton>
                                            </span>
                                        </TooltipTrigger>
                                        <TooltipContent side="right">
                                            {t('Coming soon')}
                                        </TooltipContent>
                                    </Tooltip>
                                ) : (
                                    <SidebarMenuButton
                                        asChild
                                        className="min-h-10 sm:min-h-0"
                                        isActive={active?.href === item.href}
                                        tooltip={
                                            item.count !== undefined
                                                ? `${item.title} · ${format.number(item.count)}`
                                                : item.title
                                        }
                                    >
                                        <Link
                                            href={item.href}
                                            aria-current={
                                                active?.href === item.href
                                                    ? 'location'
                                                    : undefined
                                            }
                                            aria-label={
                                                item.title === t('Upcoming') &&
                                                item.count !== undefined
                                                    ? t('Upcoming items', {
                                                          count: item.count,
                                                      })
                                                    : undefined
                                            }
                                            onSuccess={() =>
                                                setOpenMobile(false)
                                            }
                                        >
                                            {item.icon && (
                                                <item.icon aria-hidden />
                                            )}
                                            <span>{item.title}</span>
                                            {item.count !== undefined && (
                                                <span
                                                    className={
                                                        item.title ===
                                                            t('Incidents') &&
                                                        item.count > 0
                                                            ? 'ml-auto font-mono text-xs text-status-down transition-colors duration-(--motion-press-out) ease-out group-hover/menu-button:text-sidebar-accent-foreground group-active/menu-button:text-sidebar-accent-foreground group-active/menu-button:duration-(--motion-press-in)'
                                                            : 'ml-auto font-mono text-xs text-muted-foreground transition-colors duration-(--motion-press-out) ease-out group-hover/menu-button:text-sidebar-accent-foreground group-active/menu-button:text-sidebar-accent-foreground group-active/menu-button:duration-(--motion-press-in)'
                                                    }
                                                >
                                                    {format.number(item.count)}
                                                </span>
                                            )}
                                        </Link>
                                    </SidebarMenuButton>
                                )}
                            </SidebarMenuItem>
                        ))}
                    </SidebarMenu>
                </div>
            </SidebarGroupContent>
        </SidebarGroup>
    );
}
