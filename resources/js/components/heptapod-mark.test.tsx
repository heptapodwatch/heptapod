import { expect, it } from 'vitest';
import { markFrames } from '@/components/heptapod-mark';

/** The digits and colours a viewer sees, blanks left out. */
const shown = (groups: Parameters<typeof markFrames>[0]) =>
    markFrames(groups)
        .filter((frame) => frame.glyph.length > 0)
        .map((frame) => `${frame.tone ?? 'ink'}:${frame.glyph.join('')}`);

it('shows a single digit of one colour as one still frame', () => {
    expect(markFrames([{ tone: 'failed', count: 7 }])).toHaveLength(1);
});

it('plays the real number digit by digit, with a dark beat between repeated digits', () => {
    const frames = markFrames([{ tone: 'failed', count: 11 }]);
    expect(frames.map((frame) => frame.glyph.length)).toEqual([2, 0, 2, 0]);
});

it('plays every colour group in turn and skips empty ones', () => {
    expect(
        shown([
            { tone: 'down', count: 5 },
            { tone: 'failed', count: 17 },
            { tone: null, count: 0 },
        ]),
    ).toEqual(['down:afgcd', 'failed:bc', 'failed:abc']);
});

it('draws a zero', () => {
    expect(shown([{ tone: null, count: 10 }])).toEqual([
        'ink:bc',
        'ink:abcdef',
    ]);
});

it('has nothing to show when nothing is broken', () => {
    expect(markFrames([{ tone: 'down', count: 0 }])).toEqual([]);
});
