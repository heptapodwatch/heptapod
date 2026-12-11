import { MoreHorizontal } from 'lucide-react';
import {
    createContext,
    useContext,
    useEffect,
    useRef,
    useState,
    type ComponentProps,
    type ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import { IconButton } from '@/components/icon-button';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useContentWidth } from '@/components/page-container';
import { cn } from '@/lib/utils';

const InHeaderMenu = createContext(false);
/** Below this content width the header stacks and the secondary actions overflow (the header's `@2xl/content` row). */
const narrowContentWidth = 672;

type PageHeaderActionProps = Omit<ComponentProps<typeof Button>, 'onClick'> & {
    onClick?: () => void;
};

export function PageHeaderAction({
    className,
    variant,
    size,
    asChild = false,
    disabled,
    onClick,
    children,
    type,
    ...props
}: PageHeaderActionProps) {
    const inMenu = useContext(InHeaderMenu);
    if (!inMenu) {
        return (
            <Button
                type={type}
                className={className}
                variant={variant}
                size={size}
                asChild={asChild}
                disabled={disabled}
                onClick={onClick ? () => onClick() : undefined}
                {...props}
            >
                {children}
            </Button>
        );
    }

    const menuItemProps: Omit<
        ComponentProps<typeof DropdownMenuItem>,
        | 'variant'
        | 'asChild'
        | 'disabled'
        | 'className'
        | 'onSelect'
        | 'children'
    > = {
        id: props.id,
        'aria-label': props['aria-label'],
        'aria-labelledby': props['aria-labelledby'],
        'aria-describedby': props['aria-describedby'],
        'aria-expanded': props['aria-expanded'],
        'aria-haspopup': props['aria-haspopup'],
        'aria-controls': props['aria-controls'],
    };

    return (
        <DropdownMenuItem
            {...menuItemProps}
            asChild={asChild}
            disabled={disabled}
            variant={variant === 'destructive' ? 'destructive' : 'default'}
            className={className}
            onSelect={
                onClick
                    ? () => {
                          if (!disabled) onClick();
                      }
                    : undefined
            }
        >
            {children}
        </DropdownMenuItem>
    );
}

/** The header action cluster, always in this order: the primary action · the gear (SettingsGear) · More actions. */
export function PageHeaderActions({
    primary,
    gear,
    secondary,
    fullWidthOnMobile = false,
    overflowSecondary = false,
    secondaryOpen,
    onSecondaryOpenChange,
    secondaryActionCount,
    className,
}: {
    primary?: ReactNode;
    gear?: ReactNode;
    secondary?: ReactNode;
    fullWidthOnMobile?: boolean;
    /**
     * true: secondary actions overflow at every width, but a single secondary stays a button.
     * 'always': every secondary overflows, so the header shows exactly one primary plus More actions.
     */
    overflowSecondary?: boolean | 'always';
    secondaryOpen?: boolean;
    onSecondaryOpenChange?: (open: boolean) => void;
    secondaryActionCount?: number;
    className?: string;
}) {
    // A narrow content area (the phone, a sidebar beside a small window) moves the secondary actions into More.
    const narrow = (useContentWidth() ?? Infinity) < narrowContentWidth;
    const [localOpen, setLocalOpen] = useState(false);
    const open = secondaryOpen ?? localOpen;
    const setOpen = onSecondaryOpenChange ?? setLocalOpen;
    return (
        <div
            className={cn(
                'flex shrink-0 flex-wrap items-center gap-2 @2xl/content:ml-auto @2xl/content:max-w-[60%] @2xl/content:min-w-0 @2xl/content:justify-end',
                fullWidthOnMobile && 'w-full @2xl/content:w-auto',
                className,
            )}
        >
            {overflowSecondary === 'always' ||
            ((narrow || overflowSecondary) &&
                (secondaryActionCount === undefined ||
                    secondaryActionCount > 1)) ? (
                <>
                    {fullWidthOnMobile ? (
                        <div className="flex-1">{primary}</div>
                    ) : (
                        primary
                    )}
                    {gear}
                    {secondary && (
                        <ActionsOverflowMenu open={open} onOpenChange={setOpen}>
                            {secondary}
                        </ActionsOverflowMenu>
                    )}
                </>
            ) : (
                <>
                    {primary}
                    {gear}
                    {secondary}
                </>
            )}
        </div>
    );
}

/**
 * The one "More actions" overflow: a `⋯` button whose menu renders PageHeaderAction children as menu items. Shared by
 * page headers and card toolbars (CardToolbarActions). After its first open the menu stays mounted so action dialogs and
 * errors survive closing.
 */
export function ActionsOverflowMenu({
    open,
    onOpenChange,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const trigger = useRef<HTMLButtonElement>(null);
    const content = useRef<HTMLDivElement>(null);
    // Mounted on first open, then retained. A closed menu content is still a Radix dismissable layer; mounted before
    // its first open (a toolbar folding at a breakpoint while a dialog is open) it would sit above that dialog and take
    // its Escape.
    const [retained, setRetained] = useState(open);
    if (open && !retained) setRetained(true);
    // Retained menus do not rerun Radix's mount-time autofocus when reopened.
    useEffect(() => {
        if (open) content.current?.focus();
    }, [open]);
    return (
        // A retained, closed modal menu would hide the page from assistive technology.
        <DropdownMenu modal={false} open={open} onOpenChange={onOpenChange}>
            <DropdownMenuTrigger asChild>
                <IconButton
                    variant="outline"
                    label={t('More actions')}
                    ref={trigger}
                >
                    <MoreHorizontal />
                </IconButton>
            </DropdownMenuTrigger>
            {/* Keep action dialogs and async errors mounted after the menu closes. */}
            <DropdownMenuContent
                forceMount={retained || undefined}
                ref={content}
                align="end"
                className="w-64 data-[state=closed]:hidden"
                onKeyDown={(event) => {
                    if (event.key === 'Escape') {
                        event.preventDefault();
                        onOpenChange(false);
                        trigger.current?.focus();
                    }
                }}
                onInteractOutside={(event) => {
                    const target = event.detail.originalEvent.target;
                    if (
                        !open ||
                        (target instanceof Node &&
                            trigger.current?.contains(target))
                    ) {
                        event.preventDefault();
                    }
                }}
            >
                <InHeaderMenu value={true}>{children}</InHeaderMenu>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Whether a PageHeaderAction renders inside the overflow menu (for supporting text that only fits beside buttons). */
export function useInActionsMenu(): boolean {
    return useContext(InHeaderMenu);
}
