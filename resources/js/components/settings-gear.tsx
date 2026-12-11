import { Settings } from 'lucide-react';
import { IconButton } from '@/components/icon-button';
import { Link } from '@/components/link';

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
    return href === undefined ? (
        <IconButton variant="outline" label={label} onClick={onClick}>
            <Settings />
        </IconButton>
    ) : (
        <IconButton variant="outline" label={label} asChild>
            <Link href={href} aria-current={current ? 'page' : undefined}>
                <Settings />
            </Link>
        </IconButton>
    );
}
