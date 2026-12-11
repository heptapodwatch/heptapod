import type { ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

/**
 * The one icon-only control (heptapod-ui-rules Icons): `label` is its accessible name and its tooltip. With `asChild`
 * the name goes onto the child link. Menu and sheet triggers wrap it (`DropdownMenuTrigger asChild`).
 */
export function IconButton({
    label,
    size = 'icon',
    ...props
}: Omit<ComponentProps<typeof Button>, 'size' | 'aria-label'> & {
    label: string;
    size?: 'icon' | 'icon-xs';
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button size={size} aria-label={label} {...props} />
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
