import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import { Tooltip, TooltipContent, TooltipTrigger } from './tooltip';

afterEach(cleanup);

function Brand({ linked }: { linked: boolean }) {
    return (
        <div data-testid="scroller">
            <Tooltip>
                <TooltipTrigger asChild>
                    {linked ? (
                        <a href="/sites">Brand</a>
                    ) : (
                        <span tabIndex={0}>Brand</span>
                    )}
                </TooltipTrigger>
                <TooltipContent>All sites reachable</TooltipContent>
            </Tooltip>
        </div>
    );
}

it('follows an asChild trigger that swaps its element, so the tooltip anchors on the element in the page', async () => {
    const { rerender } = render(<Brand linked />);
    await act(async () => {
        fireEvent.focus(screen.getByText('Brand'));
    });
    fireEvent.blur(screen.getByText('Brand'));

    rerender(<Brand linked={false} />);
    await act(async () => {
        fireEvent.focus(screen.getByText('Brand'));
    });
    expect(screen.getAllByRole('tooltip').length).toBeGreaterThan(0);

    // Radix closes a tooltip when an ancestor of its trigger scrolls: only true for the trigger in the page.
    fireEvent.scroll(screen.getByTestId('scroller'));
    expect(screen.queryByRole('tooltip')).toBeNull();
});

it('does not open on the focus that follows a touch press, and opens on a later keyboard focus', async () => {
    render(
        <Tooltip>
            <TooltipTrigger asChild>
                <button type="button">Sites</button>
            </TooltipTrigger>
            <TooltipContent>64 sites</TooltipContent>
        </Tooltip>,
    );
    const trigger = screen.getByRole('button');

    await act(async () => {
        fireEvent.pointerDown(trigger, { pointerType: 'touch' });
        fireEvent.focus(trigger);
    });
    expect(screen.queryByRole('tooltip')).toBeNull();

    await act(async () => {
        fireEvent.pointerUp(document, { pointerType: 'touch' });
        fireEvent.blur(trigger);
        fireEvent.focus(trigger);
    });
    expect(screen.getAllByRole('tooltip').length).toBeGreaterThan(0);
});
