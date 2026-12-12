import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it } from 'vitest';
import {
    diskTone,
    memoryTone,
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

it('is Failed only while the alert is open, Warning from 10 points below the threshold of the held level, never without one', () => {
    expect(meterTone(true, null, 90)).toBe('failed');
    // Held over the threshold, but the issue has not opened yet.
    expect(meterTone(false, 95, 90)).toBe('warning');
    expect(meterTone(false, 80, 90)).toBe('warning');
    expect(meterTone(false, 79.96, 90)).toBe('neutral');
    // A broken streak (a missed report, one sample) holds no level.
    expect(meterTone(false, null, 90)).toBe('neutral');
});

it('takes each disk from the issue of its own mount', () => {
    const server = {
        issues: [{ kind: 'disk_full' as const, scope: '/srv' }],
        held: { memory: 85, disks: { '/': 50, '/srv': 95 } },
        thresholds: {
            disk_percent: 90,
            disk_minutes: 15,
            mounts: [],
            memory_percent: 90,
            memory_minutes: 10,
            load_per_core: 2,
            load_minutes: 15,
            no_report_minutes: 2,
            reboot_pending_days: 14,
        },
    };
    expect(diskTone(server, '/srv')).toBe('failed');
    expect(diskTone(server, '/')).toBe('neutral');
    expect(memoryTone(server)).toBe('warning');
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
