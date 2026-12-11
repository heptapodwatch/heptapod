import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { useState } from 'react';
import { I18nextProvider } from 'react-i18next';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import {
    FilterBar,
    FilterChip,
    FilterCombobox,
    FilterSelectTrigger,
} from '@/components/filter-bar';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectValue,
} from '@/components/ui/select';
import i18n from '@/lib/i18n';

vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
beforeEach(() => i18n.changeLanguage('en'));
afterEach(cleanup);

/** A toolbar with one fixed and one growable filter, both defaulting to "all", wired like the list pages. */
function Toolbar({ check = 'all', client = 'all', scope = '' }) {
    const [filters, setFilters] = useState({ check, client, scope });
    const change = (changes: Partial<typeof filters>) =>
        setFilters((current) => ({ ...current, ...changes }));
    return (
        <I18nextProvider i18n={i18n}>
            <FilterBar
                activeCount={0}
                filtersActive={
                    filters.check !== 'all' ||
                    filters.client !== 'all' ||
                    filters.scope !== ''
                }
                onClearFilters={() =>
                    change({ check: 'all', client: 'all', scope: '' })
                }
            >
                {filters.scope && (
                    <FilterChip
                        label="Site"
                        value={filters.scope}
                        onClear={() => change({ scope: '' })}
                    />
                )}
                <FilterCombobox
                    ariaLabel="Client"
                    options={[
                        { value: 'all', label: 'All clients' },
                        { value: '4', label: 'Acme' },
                    ]}
                    value={filters.client}
                    onValueChange={(value) => change({ client: value })}
                    onClear={
                        filters.client !== 'all'
                            ? () => change({ client: 'all' })
                            : null
                    }
                />
                <Select
                    value={filters.check}
                    onValueChange={(value) => change({ check: value })}
                >
                    <FilterSelectTrigger
                        aria-label="Check"
                        onClear={
                            filters.check !== 'all'
                                ? () => change({ check: 'all' })
                                : null
                        }
                    >
                        <SelectValue />
                    </FilterSelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">All checks</SelectItem>
                        <SelectItem value="uptime">Uptime</SelectItem>
                    </SelectContent>
                </Select>
            </FilterBar>
        </I18nextProvider>
    );
}

it('keeps the filters in the row while they fit, and folds them behind Filters when the bar is too narrow', () => {
    const box = (width: number) =>
        ({ width, top: 0, bottom: 32, left: 0, right: width }) as DOMRect;
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(
        box(160),
    );
    const width = vi
        .spyOn(HTMLElement.prototype, 'clientWidth', 'get')
        .mockReturnValue(1000);
    render(<Toolbar />);
    expect(
        screen.getByRole('button', { name: /^Filters/ }).className,
    ).toContain('hidden');
    cleanup();
    width.mockReturnValue(100);
    render(<Toolbar />);
    expect(
        screen.getByRole('button', { name: /^Filters/ }).className,
    ).not.toContain('hidden');
    vi.restoreAllMocks();
});

it('unfolds the bar again once clearing the filters frees the room', () => {
    // Only Clear filters makes the controls too wide for the 400 px bar.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(
        function (this: HTMLElement) {
            const width = this.textContent?.includes('Clear filters')
                ? 500
                : 160;
            return {
                width,
                top: 0,
                bottom: 32,
                left: 0,
                right: width,
            } as DOMRect;
        },
    );
    vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(400);
    render(<Toolbar check="uptime" />);
    const filters = () => screen.getByRole('button', { name: /^Filter/ });
    expect(filters().className).not.toContain('hidden');
    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    expect(filters().className).toContain('hidden');
    vi.restoreAllMocks();
});

it('shows no clear controls while every filter is at its default', () => {
    render(<Toolbar />);
    expect(screen.queryByRole('button', { name: /^Clear/ })).toBeNull();
});

it('resets only the cleared filter from the × inside an active control, without opening its menu', async () => {
    render(<Toolbar check="uptime" client="4" />);
    const clearCheck = screen.getByRole('button', {
        name: 'Clear Check filter',
    });
    expect(
        screen.getByRole('button', { name: 'Clear Client filter' }),
    ).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Clear filters' })).toBeTruthy();

    // A real button in the tab order, outside the trigger it sits on.
    expect(clearCheck.tabIndex).toBe(0);
    expect(
        screen.getByRole('combobox', { name: 'Check' }).contains(clearCheck),
    ).toBe(false);

    await act(async () => {
        fireEvent.click(clearCheck);
    });

    expect(screen.queryByRole('listbox')).toBeNull();
    expect(screen.getByRole('combobox', { name: 'Check' }).textContent).toBe(
        'All checks',
    );
    expect(
        screen.queryByRole('button', { name: 'Clear Check filter' }),
    ).toBeNull();
    // The other filter keeps its value and its own ×; Clear filters stays while it is active.
    expect(
        screen.getByRole('combobox', { name: 'Client' }).textContent,
    ).toContain('Acme');
    expect(
        screen.getByRole('button', { name: 'Clear Client filter' }),
    ).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Clear filters' })).toBeTruthy();
});

it('names a fixed filter and clears it without resetting another filter', async () => {
    render(<Toolbar scope="Example site" client="4" />);
    expect(screen.getByText('Example site')).toBeTruthy();

    await act(async () => {
        fireEvent.click(
            screen.getByRole('button', { name: 'Clear Site filter' }),
        );
    });

    expect(screen.queryByText('Example site')).toBeNull();
    expect(
        screen.getByRole('combobox', { name: 'Client' }).textContent,
    ).toContain('Acme');
});

it('Clear filters resets every filter and then disappears', async () => {
    render(<Toolbar check="uptime" client="4" />);

    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    });

    expect(screen.queryByRole('button', { name: /^Clear/ })).toBeNull();
    expect(screen.getByRole('combobox', { name: 'Check' }).textContent).toBe(
        'All checks',
    );
});

/** A bar whose secondary filters sit behind the Filters menu and show as chips while active. */
function MenuToolbar() {
    const [active, setActive] = useState(['Check', 'Tag']);
    return (
        <I18nextProvider i18n={i18n}>
            <FilterBar
                activeCount={0}
                filtersActive={active.length > 0}
                onClearFilters={() => setActive([])}
                menu={{
                    controls: null,
                    activeCount: active.length,
                    chips: active.map((label) => (
                        <FilterChip
                            key={label}
                            label={label}
                            onClear={() =>
                                setActive((current) =>
                                    current.filter((item) => item !== label),
                                )
                            }
                        />
                    )),
                }}
            />
        </I18nextProvider>
    );
}

it('moves focus to the next chip, then to the Filters button, as chips are cleared', async () => {
    render(<MenuToolbar />);
    const clearCheck = screen.getByRole('button', {
        name: 'Clear Check filter',
    });
    clearCheck.focus();
    await act(async () => {
        fireEvent.click(clearCheck);
    });
    const clearTag = screen.getByRole('button', { name: 'Clear Tag filter' });
    expect(document.activeElement).toBe(clearTag);

    await act(async () => {
        fireEvent.click(clearTag);
    });
    expect(document.activeElement).toBe(
        screen.getByRole('button', { name: 'Filters' }),
    );
});
