import { Settings } from 'lucide-react';
import { Link } from '@/components/link';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

/**
 * The settings of the thing a page shows, when it has no rail (heptapod-ui-rules Settings of a thing): icon-only, named
 * by its label and tooltip, between the primary action and More. A link to a settings page or a button for a sheet.
 */
export function SettingsGear({
    label,
    href,
    current = false,
    onClick,
}: { label: string } & (
    | { href: string; current?: boolean; onClick?: never }
    | { onClick: () => void; href?: never; current?: never }
)) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                {href === undefined ? (
                    <Button
                        variant="outline"
                        size="icon"
                        aria-label={label}
                        onClick={onClick}
                    >
                        <Settings aria-hidden />
                    </Button>
                ) : (
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={href}
                            aria-label={label}
                            aria-current={current ? 'page' : undefined}
                        >
                            <Settings aria-hidden />
                        </Link>
                    </Button>
                )}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
