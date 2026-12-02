import { act, render, screen } from '@testing-library/react';
import i18n from 'i18next';
import { memo } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { useFormat } from './use-format';
import { ViewerTimezoneProvider } from './use-viewer-timezone';

vi.unmock('@/hooks/use-viewer-timezone');
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { timezone: 'Europe/Berlin' } }),
}));

afterEach(() => vi.useRealTimers());

// Memoized like a list row: only the provider can make it render again.
const Checked = memo(function Checked({ value }: { value: string }) {
    return (
        <span data-testid="checked">{useFormat().listTime(value).label}</span>
    );
});

it('turns Today into Yesterday at the viewer’s midnight in an unchanged memoized row', () => {
    // 23:58 in Berlin (CEST); the row was checked at 22:00 Berlin time.
    vi.useFakeTimers({ now: new Date('2026-10-21T21:58:00Z') });
    render(
        <ViewerTimezoneProvider>
            <Checked value="2026-10-21T20:00:00Z" />
        </ViewerTimezoneProvider>,
    );
    expect(screen.getByTestId('checked').textContent).toMatch(
        new RegExp(`^${i18n.t('Today')} · `),
    );

    act(() => {
        vi.advanceTimersByTime(2 * 60_000);
    });

    expect(screen.getByTestId('checked').textContent).toMatch(
        new RegExp(`^${i18n.t('Yesterday')} · `),
    );
});
