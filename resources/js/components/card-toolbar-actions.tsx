import { useState, type ReactNode } from 'react';
import { ActionsOverflowMenu } from '@/components/page-header-actions';
import { useWidthProbe } from '@/hooks/use-width-probe';

/** Below this width of its card header the toolbar folds its actions into More: a 512 px card less its 2 × 16 px padding. */
const narrowHeaderWidth = 480;

/**
 * A card header's action row (heptapod-ui-rules Cards). In a card of 512 px and wider every action is a plain button;
 * in a narrower one they move into the shared "More actions" menu so the card title keeps its width. Actions are
 * PageHeaderAction elements; anything that must stay mounted when the menu closes (a fallback dialog) goes into `outside`.
 */
export function CardToolbarActions({
    children,
    outside,
    primary,
    exportAction,
    menu,
}: {
    children?: ReactNode;
    outside?: ReactNode;
    /** Keep one primary visible and put the remaining actions in More at every width. */
    primary?: ReactNode;
    /** The card's ExportButton: first and visible at every width; only the other actions fold in a narrow card. */
    exportAction?: ReactNode;
    /** The More menu's state, for a deep link that opens an action inside it (`#snooze`). */
    menu?: { open: boolean; setOpen: (open: boolean) => void };
}) {
    // Measured, not a container query: the actions own dialogs and open state (a snooze menu, a deep link that opens
    // More), so they render once, as buttons or in More. The probe spans the card header (`CardHeader` is positioned).
    const [widthProbe, width] = useWidthProbe();
    const narrow = width !== null && width < narrowHeaderWidth;
    const [ownOpen, setOwnOpen] = useState(false);
    const open = menu?.open ?? ownOpen;
    const setOpen = menu?.setOpen ?? setOwnOpen;
    return (
        <>
            {primary ? (
                <div className="flex items-center gap-2">
                    {primary}
                    {children && (
                        <ActionsOverflowMenu open={open} onOpenChange={setOpen}>
                            {children}
                        </ActionsOverflowMenu>
                    )}
                </div>
            ) : narrow ? (
                <div className="flex items-center gap-2">
                    {exportAction}
                    {children && (
                        <ActionsOverflowMenu open={open} onOpenChange={setOpen}>
                            {children}
                        </ActionsOverflowMenu>
                    )}
                </div>
            ) : (
                <div className="flex flex-wrap items-center justify-end gap-2">
                    {exportAction}
                    {children}
                </div>
            )}
            {outside}
            {widthProbe}
        </>
    );
}
