import { ClientMark } from '@/components/client-mark';
import { SiteAvatar } from '@/components/site-avatar';
import { router } from '@inertiajs/react';
import { defaultFilter } from 'cmdk';
import {
    Keyboard,
    LogOut,
    Monitor,
    Moon,
    Plus,
    Search,
    Server,
    Sun,
} from 'lucide-react';
import {
    useEffect,
    useRef,
    useState,
    type ComponentProps,
    type ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import { StatusBadge } from '@/components/monitoring';
import { siteHost } from '@/components/entity-combobox';
import { ServerStateBadge } from '@/components/server-values';
import { Button } from '@/components/ui/button';
import {
    CommandDialog,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
    CommandSeparator,
    CommandShortcut,
} from '@/components/ui/command';
import { Kbd } from '@/components/ui/kbd';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { useFormat } from '@/hooks/use-format';
import type { NavigationEntry } from '@/lib/navigation';
import { logout, search as searchRoute } from '@/routes';
import { show as siteShow, create as sitesCreate } from '@/routes/sites';
import { show as clientShow } from '@/routes/clients';
import { incidentUrl } from '@/lib/incident-url';
import { show as serverShow } from '@/routes/servers';

const empty: Heptapod.Data.Ui.SearchResultsData = {
    sites: [],
    clients: [],
    incidents: [],
    servers: [],
};

// The server matched and ranked its results (similar words included); cmdk ranks only the local commands, and keeps the
// server's order because every result scores the same.
const serverResult = 'result:';
const paletteFilter = (value: string, search: string, keywords?: string[]) =>
    value.startsWith(serverResult) ? 1 : defaultFilter(value, search, keywords);

/** A search result: a leading visual, a truncated title, a muted meta line (two clamped lines for incidents) and an optional badge. */
function PaletteResult({
    value,
    onSelect,
    visual,
    title,
    meta,
    metaLines = 1,
    badge,
}: {
    value: string;
    onSelect: () => void;
    visual: ReactNode;
    title: string;
    meta: ReactNode;
    metaLines?: 1 | 2;
    badge?: ReactNode;
}) {
    return (
        <CommandItem value={value} onSelect={onSelect}>
            {visual}
            <span className="min-w-0 flex-1">
                <span className="block truncate">{title}</span>
                <span
                    className={cn(
                        'text-xs text-muted-foreground',
                        metaLines === 2 ? 'line-clamp-2' : 'block truncate',
                    )}
                >
                    {meta}
                </span>
            </span>
            {badge}
        </CommandItem>
    );
}

export function CommandPaletteTrigger({
    onClick,
    compact = false,
    collapsed = false,
    className,
}: {
    onClick: (trigger: HTMLButtonElement) => void;
    compact?: boolean;
    collapsed?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const iconOnly = compact || collapsed;
    const button = (
        <Button
            variant={collapsed ? 'ghost' : 'outline'}
            size={iconOnly ? 'icon' : 'default'}
            className={cn(
                collapsed
                    ? 'rounded-md hover:text-sidebar-accent-foreground'
                    : !compact && 'group/search w-full justify-start gap-2',
                className,
            )}
            aria-label={t(compact ? 'Open command palette' : 'Search')}
            aria-haspopup="dialog"
            data-command-palette-trigger={compact ? 'mobile' : 'sidebar'}
            onClick={(event) => onClick(event.currentTarget)}
        >
            <Search aria-hidden />
            {!iconOnly && (
                <>
                    <span className="min-w-0 flex-1 truncate text-left text-xs text-muted-foreground transition-colors duration-(--motion-press-out) ease-out group-hover/search:text-foreground group-active/search:text-foreground group-active/search:duration-(--motion-press-in)">
                        {t('Search')}
                    </span>
                    <Kbd>⌘K</Kbd>
                </>
            )}
        </Button>
    );
    // Only the collapsed rail hides the label; elsewhere a tooltip would repeat it and take the first Escape.
    if (compact || !collapsed) return button;
    return (
        <Tooltip>
            <TooltipTrigger asChild>{button}</TooltipTrigger>
            <TooltipContent side="right" align="center">
                {t('Search')} <Kbd>⌘K</Kbd>
            </TooltipContent>
        </Tooltip>
    );
}

export function CommandPalette({
    open,
    onOpenChange: setOpen,
    onOpen,
    onCloseAutoFocus,
    destinations,
    onShowShortcuts,
}: {
    open: boolean;
    onOpenChange: (open: boolean | ((current: boolean) => boolean)) => void;
    onOpen: (element: Element | null) => void;
    onCloseAutoFocus: NonNullable<
        ComponentProps<typeof CommandDialog>['onCloseAutoFocus']
    >;
    /** Visible navigation destinations; the palette offers "Go to" for each href once. */
    destinations: NavigationEntry[];
    onShowShortcuts: () => void;
}) {
    const { t } = useTranslation();
    const { updateAppearance } = useAppearance();
    // One command per address: the specific destination (System health, Profile) takes the place of the rail entry that
    // leads to it (System, Settings), whose title stays a keyword, so the command has the name and icon `?` lists.
    const goTo = destinations.reduce<
        { entry: NavigationEntry; keywords: string[]; shortcut?: string }[]
    >((commands, entry) => {
        const keywords = (entry.keywords ?? []).map((keyword) => t(keyword));
        const existing = commands.find(
            (command) => command.entry.href === entry.href,
        );
        if (!existing)
            commands.push({ entry, keywords, shortcut: entry.shortcut });
        else {
            const [wrapper, specific] =
                existing.entry.match === undefined
                    ? [entry, existing.entry]
                    : [existing.entry, entry];
            existing.entry = specific;
            existing.keywords.push(t(wrapper.title), ...keywords);
            existing.shortcut ??= entry.shortcut;
        }
        return commands;
    }, []);
    const themes: { value: Appearance; label: string; icon: typeof Sun }[] = [
        { value: 'light', label: 'Light', icon: Sun },
        { value: 'dark', label: 'Dark', icon: Moon },
        { value: 'system', label: 'System', icon: Monitor },
    ];
    const close = () => {
        setOpen(false);
        setQuery('');
    };
    const format = useFormat();
    const latestOpen = useRef(open);
    latestOpen.current = open;
    const [query, setQuery] = useState('');
    // The server's answer and the query it answers: an older answer is never shown for the next query.
    const [answer, setAnswer] = useState({ query: '', results: empty });
    const results = answer.query === query.trim() ? answer.results : empty;
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);
    const [retryCount, setRetryCount] = useState(0);
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            ) {
                event.preventDefault();
                if (!latestOpen.current) onOpen(document.activeElement);
                setOpen((value) => !value);
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [setOpen, onOpen]);
    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        const searched = query.trim();
        const timer = setTimeout(async () => {
            setLoading(true);
            setError(false);
            try {
                const response = await fetch(
                    searchRoute.url({ query: { q: searched } }),
                    {
                        signal: controller.signal,
                        headers: { Accept: 'application/json' },
                    },
                );
                if (!response.ok)
                    throw new Error(
                        'Search request failed: ' + response.status,
                    );
                const data: Heptapod.Data.Ui.SearchResultsData =
                    await response.json();
                setAnswer({ query: searched, results: data });
            } catch (failure) {
                if (!controller.signal.aborted) {
                    console.error(failure);
                    setError(true);
                }
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 150);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [open, query, retryCount]);
    const navigate = (url: string) => {
        setOpen(false);
        setQuery('');
        router.visit(url);
    };
    return (
        <>
            <CommandDialog
                open={open}
                onOpenChange={setOpen}
                onCloseAutoFocus={onCloseAutoFocus}
                filter={paletteFilter}
                title={t('Command palette')}
                description={t('Search sites, clients, actions…')}
            >
                <CommandInput
                    value={query}
                    onValueChange={setQuery}
                    placeholder={t('Search sites, clients, actions…')}
                />
                <CommandList className="h-[min(300px,50dvh)] shrink-0">
                    {/* Local commands stay mounted while the search request runs, so cmdk ranks them on every keystroke. */}
                    {!loading && !error && (
                        <CommandEmpty>
                            {t('No matches. Try another search.')}
                        </CommandEmpty>
                    )}
                    {/* cmdk 1.1 does not reorder groups by score (its group lookup misses the generated id), so
                        destinations come first, as in the sidebar; items still rank within each group. */}
                    <CommandGroup heading={t('Go to')}>
                        {goTo.map(({ entry, keywords, shortcut }) => (
                            <CommandItem
                                key={entry.href}
                                value={`${t('Go to')} ${t(entry.title)}`}
                                keywords={keywords}
                                onSelect={() => navigate(entry.href)}
                            >
                                <entry.icon aria-hidden />
                                {t(entry.title)}
                                {shortcut && (
                                    <CommandShortcut>
                                        G {shortcut.toUpperCase()}
                                    </CommandShortcut>
                                )}
                            </CommandItem>
                        ))}
                    </CommandGroup>
                    <CommandGroup heading={t('Actions')}>
                        <CommandItem
                            value={t('Add site')}
                            onSelect={() => navigate(sitesCreate.url())}
                        >
                            <Plus />
                            {t('Add site')}
                        </CommandItem>
                        {themes.map((theme) => (
                            <CommandItem
                                key={theme.value}
                                value={`${t('Theme')}: ${t(theme.label)}`}
                                onSelect={() => {
                                    updateAppearance(theme.value);
                                    close();
                                }}
                            >
                                <theme.icon />
                                {t('Theme')}: {t(theme.label)}
                            </CommandItem>
                        ))}
                        <CommandItem
                            value={t('Keyboard shortcuts')}
                            onSelect={() => {
                                close();
                                onShowShortcuts();
                            }}
                        >
                            <Keyboard />
                            {t('Keyboard shortcuts')}
                            <CommandShortcut>?</CommandShortcut>
                        </CommandItem>
                        <CommandItem
                            value={t('Log out')}
                            onSelect={() => {
                                close();
                                router.flushAll();
                                router.post(logout.url());
                            }}
                        >
                            <LogOut />
                            {t('Log out')}
                        </CommandItem>
                    </CommandGroup>
                    {error ? (
                        <div
                            role="alert"
                            className="flex items-center justify-between gap-3 p-3 text-sm text-foreground"
                        >
                            <span>{t('Search unavailable')}</span>
                            <Button
                                variant="outline"
                                onClick={() =>
                                    setRetryCount((count) => count + 1)
                                }
                            >
                                {t('Retry')}
                            </Button>
                        </div>
                    ) : loading ? (
                        <p
                            role="status"
                            className="p-3 text-sm text-muted-foreground"
                        >
                            {t('Searching…')}
                        </p>
                    ) : (
                        <>
                            {(results.sites.length > 0 ||
                                results.clients.length > 0 ||
                                results.incidents.length > 0 ||
                                results.servers.length > 0) && (
                                <CommandSeparator />
                            )}
                            {results.sites.length > 0 && (
                                <CommandGroup heading={t('Sites')}>
                                    {results.sites.map((site) => (
                                        <PaletteResult
                                            key={site.id}
                                            value={`${serverResult}site:${site.id}`}
                                            onSelect={() =>
                                                navigate(siteShow.url(site.id))
                                            }
                                            visual={
                                                <SiteAvatar
                                                    name={site.name}
                                                    iconUrl={site.icon_url}
                                                    iconBacking={
                                                        site.icon_backing
                                                    }
                                                />
                                            }
                                            title={site.name}
                                            meta={[
                                                site.client_name,
                                                siteHost(site.url),
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                            badge={
                                                <StatusBadge
                                                    state={site.state}
                                                />
                                            }
                                        />
                                    ))}
                                </CommandGroup>
                            )}
                            {results.servers.length > 0 && (
                                <CommandGroup heading={t('servers.title')}>
                                    {results.servers.map((server) => (
                                        <PaletteResult
                                            key={server.id}
                                            value={`${serverResult}server:${server.id}`}
                                            onSelect={() =>
                                                navigate(
                                                    serverShow.url(server.id),
                                                )
                                            }
                                            visual={<Server />}
                                            title={server.name}
                                            meta={[
                                                server.hostname,
                                                server.ips[0],
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                            badge={
                                                <ServerStateBadge
                                                    server={server}
                                                />
                                            }
                                        />
                                    ))}
                                </CommandGroup>
                            )}
                            {results.clients.length > 0 && (
                                <CommandGroup heading={t('Clients')}>
                                    {results.clients.map((client) => (
                                        <CommandItem
                                            key={client.id}
                                            value={`${serverResult}client:${client.id}`}
                                            onSelect={() =>
                                                navigate(
                                                    clientShow.url(client.id),
                                                )
                                            }
                                        >
                                            <span className="inline-flex items-center gap-2">
                                                <ClientMark
                                                    client={client}
                                                    small
                                                />
                                                {client.name}
                                            </span>
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            )}
                            {results.incidents.length > 0 && (
                                <CommandGroup heading={t('Incidents')}>
                                    {results.incidents.map((incident) => (
                                        <PaletteResult
                                            key={incident.id}
                                            value={`${serverResult}incident:${incident.id}`}
                                            onSelect={() =>
                                                navigate(
                                                    incidentUrl(
                                                        incident.site_id,
                                                        incident,
                                                    ),
                                                )
                                            }
                                            visual={
                                                <SiteAvatar
                                                    name={incident.site_name}
                                                    iconUrl={incident.icon_url}
                                                    iconBacking={
                                                        incident.icon_backing
                                                    }
                                                />
                                            }
                                            title={`#${format.number(incident.id)} · ${incident.site_name}`}
                                            meta={format.issueHeadline(
                                                {
                                                    ...incident,
                                                    fallback: incident.summary
                                                        ? format.summary(
                                                              incident.summary,
                                                              incident.summary_params,
                                                          )
                                                        : t(
                                                              incident.cause ===
                                                                  'errored'
                                                                  ? 'Check could not run'
                                                                  : 'Check failed',
                                                          ),
                                                },
                                                true,
                                            )}
                                            metaLines={2}
                                        />
                                    ))}
                                </CommandGroup>
                            )}
                        </>
                    )}
                </CommandList>
                <div className="flex items-center gap-2 border-t p-3 text-xs text-muted-foreground">
                    <Kbd>↑ ↓</Kbd>
                    {t('Navigate')}
                    <Kbd>↵</Kbd>
                    {t('Open')}
                    <Kbd>Esc</Kbd>
                    {t('Close')}
                </div>
            </CommandDialog>
        </>
    );
}
