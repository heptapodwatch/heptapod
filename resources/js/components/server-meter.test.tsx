import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import {
    meterTone,
    ServerMeter,
    type ServerMeterTone,
} from '@/components/server-meter';

afterEach(cleanup);

function meter(tone: ServerMeterTone, marker: number | null = 40) {
    cleanup();
    const { container } = render(
        <ServerMeter
            value={tone === 'failed' ? 95 : 60}
            marker={marker}
            threshold={90}
            tone={tone}
            label="RAM: peak 60 %"
            text="60"
            failedWord="Low memory"
        />,
    );
    const part = (name: string) =>
        container.querySelector(`[data-part="${name}"]`);
    return {
        text: container.textContent,
        line: part('value')?.getAttribute('stroke'),
        lineEnd: Number(part('value')?.getAttribute('x2')),
        tick: Number(part('threshold')?.getAttribute('x1')),
        marker: part('marker'),
    };
}

it('colours by the level against the threshold: Failed at or over it, Warning within 10 points below, else neutral', () => {
    expect(meterTone(90, 90)).toBe('failed');
    expect(meterTone(80, 90)).toBe('warning');
    expect(meterTone(79.9, 90)).toBe('neutral');
});

it('draws a fine value in ink and says nothing more than its number', () => {
    const fine = meter('neutral');
    expect(fine.line).toBe('var(--foreground)');
    expect(fine.text).toBe('60');
    expect(fine.lineEnd).toBeLessThan(fine.tick);
    expect(screen.getByRole('img', { name: 'RAM: peak 60 %' })).toBeTruthy();
});

it('names near and over in words as well as colour, and runs an over value through the threshold cut', () => {
    const near = meter('warning');
    expect(near.line).toBe('var(--status-warn)');
    expect(near.text).toBe('60Near threshold');

    const over = meter('failed');
    expect(over.line).toBe('var(--status-down)');
    expect(over.text).toBe('60Low memory');
    expect(over.lineEnd).toBeGreaterThan(over.tick);
});

it('marks the other value with a ring only when there is one', () => {
    expect(meter('neutral', 40).marker).not.toBeNull();
    expect(meter('neutral', null).marker).toBeNull();
});
