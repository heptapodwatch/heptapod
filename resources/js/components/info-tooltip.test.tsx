import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import { InfoTooltip } from './info-tooltip';

afterEach(cleanup);

it('opens on a tap that sets the controlled open state before any hover or focus, and describes the button', () => {
    render(<InfoTooltip>Checks run every minute.</InfoTooltip>);
    const button = screen.getByRole('button');

    fireEvent.click(button);

    const description = document.getElementById(
        button.getAttribute('aria-describedby') ?? '',
    );
    expect(description?.textContent).toBe('Checks run every minute.');
    expect(
        screen.getAllByRole('tooltip').map((tooltip) => tooltip.textContent),
    ).toContain('Checks run every minute.');
});
