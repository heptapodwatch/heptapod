import { edit as profileEdit } from '@/routes/profile';
import { index as runsIndex } from '@/routes/system/runs';
import { index as serversIndex } from '@/routes/servers';
import { edit as securityEdit } from '@/routes/security';
import { edit as alertsEdit } from '@/routes/settings/alerts';
import { edit as apiTokensEdit } from '@/routes/settings/api-tokens';
import { edit as importEdit } from '@/routes/settings/import/ohdear';
import { edit as emailEdit } from '@/routes/settings/email';
import { edit as instanceEdit } from '@/routes/settings/instance';
import { index as membersIndex } from '@/routes/settings/members';
import {
    edit as notificationsEdit,
    team as teamNotifications,
} from '@/routes/settings/notifications';
import { health as systemHealth } from '@/routes/system';
import { edit as updatesEdit } from '@/routes/system/updates';
import type { Auth } from '@/types';
import {
    Activity,
    Bell,
    BellRing,
    CalendarDays,
    Cpu,
    Gauge,
    Globe,
    HeartPulse,
    History,
    Import,
    KeyRound,
    Mail,
    RefreshCw,
    RotateCw,
    Server,
    Settings,
    Shield,
    Siren,
    SlidersHorizontal,
    UserRound,
    Users,
    UsersRound,
    Wrench,
    type LucideIcon,
} from 'lucide-react';

/**
 * App sidebar groups, one per question (does anything need me, what do I watch, for whom, when) and the footer; then
 * the Settings rail groups, then the System rail.
 */
export type NavigationGroup =
    | 'Status'
    | 'Watched'
    | 'Clients'
    | 'When'
    | 'More'
    | 'Footer'
    | 'You'
    | 'Alerts'
    | 'Team'
    | 'System'
    | 'Instance';

export type NavigationEntry = {
    /** Translation key; the nav label and the destination's h1 use the same key. */
    title: string;
    href: string;
    icon: LucideIcon;
    group: NavigationGroup;
    /** Shared `auth` flag that must be true for the entry to show. */
    permission?: Exclude<keyof Auth, 'user'>;
    /** Path prefix the entry owns; the longest matching entry is the active one. An entry with a rail owns the rail's paths. */
    match?: string;
    /** Further prefixes the entry owns; a trailing slash owns only the pages below it, not the prefix itself. */
    owns?: string[];
    /** Second key of the `G` then key navigation shortcut. */
    shortcut?: string;
};

/**
 * Every navigation destination, once, in priority order. Sidebar, the Settings and System rails, command palette and
 * shortcuts read this list: the daily monitoring views first, then Planning & history, then System.
 */
export const navigation: NavigationEntry[] = [
    {
        title: 'Status',
        href: '/status',
        icon: Activity,
        group: 'Status',
        shortcut: 't',
    },
    {
        title: 'Sites',
        href: '/sites',
        icon: Globe,
        group: 'Watched',
        // An incident belongs to a site's check, so its page keeps Sites current; the list at /incidents is its own entry.
        owns: ['/incidents/'],
        shortcut: 's',
    },
    {
        title: 'servers.title',
        href: serversIndex.url(),
        icon: Server,
        group: 'Watched',
        permission: 'canViewServers',
        shortcut: 'v',
    },
    {
        title: 'System',
        href: systemHealth.url(),
        icon: Cpu,
        group: 'Watched',
        match: '/system',
    },
    {
        title: 'Clients',
        href: '/clients',
        icon: Users,
        group: 'Clients',
        shortcut: 'c',
    },
    {
        title: 'Incidents',
        href: '/incidents',
        icon: Siren,
        group: 'When',
        shortcut: 'i',
    },
    {
        title: 'Maintenance',
        href: '/maintenance',
        icon: Wrench,
        group: 'When',
        shortcut: 'm',
    },
    // Not in the sidebar: the search palette and the G shortcuts open them.
    {
        title: 'Activity',
        href: '/activity',
        icon: History,
        group: 'More',
        shortcut: 'a',
    },
    {
        title: 'Upcoming',
        href: '/upcoming',
        icon: CalendarDays,
        group: 'More',
        shortcut: 'u',
    },
    {
        title: 'Settings',
        href: profileEdit.url(),
        icon: Settings,
        group: 'Footer',
        match: '/settings',
    },
    {
        title: 'Profile',
        href: profileEdit.url(),
        icon: UserRound,
        group: 'You',
    },
    {
        title: 'Security',
        href: securityEdit.url(),
        icon: Shield,
        group: 'You',
    },
    {
        title: 'API tokens',
        href: apiTokensEdit.url(),
        icon: KeyRound,
        group: 'You',
    },
    {
        title: 'My notifications',
        href: notificationsEdit.url(),
        icon: Bell,
        group: 'Alerts',
    },
    {
        title: 'Notifications',
        href: teamNotifications.url(),
        icon: BellRing,
        group: 'Alerts',
        permission: 'canManageChannels',
    },
    {
        title: 'alert_sensitivity.title',
        href: alertsEdit.url(),
        icon: Gauge,
        group: 'Alerts',
        permission: 'canManageChannels',
    },
    {
        title: 'Members',
        href: membersIndex.url(),
        icon: UsersRound,
        group: 'Team',
        permission: 'canManageMembers',
    },
    {
        title: 'Import',
        href: importEdit.url(),
        icon: Import,
        group: 'Team',
        permission: 'canManageMembers',
    },
    {
        title: 'System health',
        href: systemHealth.url(),
        icon: HeartPulse,
        group: 'System',
        permission: 'canViewSystemHealth',
        shortcut: 'h',
    },
    {
        title: 'Runs',
        href: runsIndex.url(),
        icon: RotateCw,
        group: 'System',
        shortcut: 'r',
    },
    {
        title: 'Updates & backups',
        href: updatesEdit.url(),
        icon: RefreshCw,
        group: 'System',
        permission: 'canViewUpdates',
        shortcut: 'b',
    },
    {
        title: 'General',
        href: instanceEdit.url(),
        icon: SlidersHorizontal,
        group: 'Instance',
        permission: 'canManageInstance',
    },
    {
        title: 'settings.email.title',
        href: emailEdit.url(),
        icon: Mail,
        group: 'Instance',
        permission: 'canManageInstance',
    },
];

export const settingsGroups = ['You', 'Alerts', 'Team', 'Instance'] as const;

/** The sidebar's groups in order; a line separates them, they carry no titles. */
export const sidebarGroups = ['Status', 'Watched', 'Clients', 'When'] as const;

export const appSidebarNavigation = navigation.filter(
    (entry) =>
        (sidebarGroups as readonly string[]).includes(entry.group) ||
        entry.group === 'Footer',
);

export function visibleNavigation(auth: Auth): NavigationEntry[] {
    return navigation.filter(
        (entry) => entry.permission === undefined || auth[entry.permission],
    );
}

function owns(prefix: string, path: string): boolean {
    return path === prefix || path.startsWith(`${prefix}/`);
}

/** The entry whose path prefix matches the current path most specifically, so Runs wins over System health on /system/runs. */
export function activeNavigationEntry(
    entries: NavigationEntry[],
    path: string,
): NavigationEntry | undefined {
    let active: NavigationEntry | undefined;
    let length = -1;
    for (const entry of entries) {
        for (const prefix of [
            entry.match ?? entry.href,
            ...(entry.owns ?? []),
        ]) {
            const matches = prefix.endsWith('/')
                ? path.startsWith(prefix)
                : owns(prefix, path);
            if (matches && prefix.length > length) {
                active = entry;
                length = prefix.length;
            }
        }
    }
    return active;
}
