import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import {
    AlertSensitivityOptions,
    draftOf,
    exampleDurations,
    exampleMessages,
    type Sensitivity,
    type SensitivityDraft,
} from '@/components/alert-sensitivity-options';

// Strict, Balanced, Relaxed, Patient, YOLO and Custom 60 min / 10 checks.
const timings = [
    [2, 1, 'standard'],
    [5, 3, 'standard'],
    [15, 3, 'daily'],
    [30, 3, 'daily'],
    [60, 3, 'daily'],
    [60, 10, 'standard'],
] as const;

it('derives timing examples that show a quiet outage, an alerted one and distinct message lists', () => {
    for (const [minutes, checks, reminders] of timings) {
        const lists = exampleDurations(minutes, reminders).map((duration) =>
            exampleMessages(duration, minutes, checks, reminders)
                .map((message) => message.kind)
                .join(','),
        );
        expect(lists[0], `${minutes}/${checks}`).toBe('');
        expect(lists[1], `${minutes}/${checks}`).toBe('alert,recovery');
        // "After 1 h, 4 h and 1 day" shows its first reminder; "Once, after a day" reminds after 24 h and adds no example.
        expect(lists.slice(2), `${minutes}/${checks}`).toEqual(
            reminders === 'standard' ? ['alert,reminder,recovery'] : [],
        );
        expect(new Set(lists).size).toBe(lists.length);
    }
});

const preset = (
    name: NonNullable<Sensitivity['preset']>,
    minutes: number,
    checks: number,
): Sensitivity => ({
    alert_after_minutes: minutes,
    alert_recovery_checks: checks,
    alert_confirms_other_checks: name !== 'strict',
    alert_reminders:
        name === 'strict' || name === 'balanced' ? 'standard' : 'daily',
    inherited: false,
    preset: name,
});
const presets = [
    preset('strict', 2, 1),
    preset('balanced', 5, 3),
    preset('relaxed', 15, 3),
    preset('patient', 30, 3),
    preset('yolo', 60, 3),
];
const bounds = {
    minutes_min: 2,
    minutes_max: 1440,
    stored_minutes_min: 1,
    stored_minutes_max: 10080,
    recovery_min: 1,
    recovery_max: 10,
};
const options = (
    value: SensitivityDraft,
    errors: Partial<Record<keyof SensitivityDraft, string>> = {},
) => (
    <AlertSensitivityOptions
        value={value}
        savedMinutes={value.alert_after_minutes ?? 30}
        bounds={bounds}
        presets={presets}
        onChange={() => {}}
        errors={errors}
    />
);
afterEach(cleanup);
const customShown = () =>
    screen.getByRole('button', { name: 'Custom timing and example' });

it('keeps the custom timing and example closed for a preset and open for a saved custom timing', () => {
    const { unmount } = render(options(draftOf(presets[2]!)));
    expect(customShown().getAttribute('aria-expanded')).toBe('false');
    expect(document.querySelector('[data-sensitivity-example]')).toBeNull();
    unmount();

    render(options({ ...draftOf(presets[2]!), alert_after_minutes: 45 }));
    expect(customShown().getAttribute('aria-expanded')).toBe('true');
    // The example follows the draft: an outage just past 45 min alerts.
    expect(
        document.querySelector('[data-sensitivity-outage="60"]'),
    ).not.toBeNull();
});

it('opens the custom timing on every refusal of a field, and shows the error at it', () => {
    const value = draftOf(presets[1]!);
    const refusal = () => ({ alert_after_minutes: 'Enter 2 to 1440 minutes.' });
    const { rerender } = render(options(value));
    expect(customShown().getAttribute('aria-expanded')).toBe('false');

    const first = refusal();
    rerender(options(value, first));
    expect(customShown().getAttribute('aria-expanded')).toBe('true');
    const minutes = screen.getByLabelText('Alert after (failed minutes)');
    expect(minutes.getAttribute('aria-describedby')).toContain(
        screen.getByText('Enter 2 to 1440 minutes.').id,
    );

    // Closed by hand, it stays closed until the server refuses again, even with the same error.
    fireEvent.click(customShown());
    rerender(options(value, first));
    expect(customShown().getAttribute('aria-expanded')).toBe('false');
    rerender(options(value, refusal()));
    expect(customShown().getAttribute('aria-expanded')).toBe('true');
});
