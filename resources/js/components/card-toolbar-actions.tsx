import { useState, type ReactNode } from 'react';
import { ActionsOverflowMenu } from '@/components/page-header-actions';
import { useElementWidth } from '@/hooks/use-element-width';

/** Below this width of its card (or sheet, dialog, page) the toolbar folds its actions into More. */
const narrowCardWidth = 512;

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
    // The toolbar's own row changes with its form, so it measures the card around it.
    const [row, setRow] = useState<HTMLDivElement | null>(null);
    const width = useElementWidth(
        row?.closest(
            '[data-slot="card"], [data-slot="sheet-content"], [data-slot="dialog-content"], [data-page-container]',
        ) ?? null,
    );
    const narrow = width !== null && width < narrowCardWidth;
    const [ownOpen, setOwnOpen] = useState(false);
    const open = menu?.open ?? ownOpen;
    const setOpen = menu?.setOpen ?? setOwnOpen;
    return (
        <>
            {primary ? (
                <div ref={setRow} className="flex items-center gap-2">
                    {primary}
                    {children && (
                        <ActionsOverflowMenu open={open} onOpenChange={setOpen}>
                            {children}
                        </ActionsOverflowMenu>
                    )}
                </div>
            ) : narrow ? (
                <div ref={setRow} className="flex items-center gap-2">
                    {exportAction}
                    {children && (
                        <ActionsOverflowMenu open={open} onOpenChange={setOpen}>
                            {children}
                        </ActionsOverflowMenu>
                    )}
                </div>
            ) : (
                <div
                    ref={setRow}
                    className="flex flex-wrap items-center justify-end gap-2"
                >
                    {exportAction}
                    {children}
                </div>
            )}
            {outside}
        </>
    );
}
