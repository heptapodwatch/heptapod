import { useEffect, useMemo, useState } from 'react';

/**
 * The Heptapod mark: an H lit on one seven-segment digit (heavy variant, 120-unit grid).
 * Segments a–g follow the usual seven-segment naming; the H lights b c e f g and keeps a and d as ghosts.
 * State changes only opacity and fill colour; the hover "step apart" in heptapod-mark.css is the only movement.
 */
type Segment = 'a' | 'b' | 'c' | 'd' | 'e' | 'f' | 'g';

const thickness = 13;
const gap = 2.5;
const [left, right, top, middle, bottom] = [40, 80, 26, 60, 94];
const vertical = (x: number, from: number, to: number) => ({
    x: x - thickness / 2,
    y: from,
    width: thickness,
    height: to - from,
});
const horizontal = (y: number) => ({
    x: left + thickness / 2 + gap,
    y: y - thickness / 2,
    width: right - left - thickness - 2 * gap,
    height: thickness,
});
const segments: Record<Segment, ReturnType<typeof horizontal>> = {
    a: horizontal(top),
    b: vertical(right, top + gap, middle - gap),
    c: vertical(right, middle + gap, bottom - gap),
    d: horizontal(bottom),
    e: vertical(left, middle + gap, bottom - gap),
    f: vertical(left, top + gap, middle - gap),
    g: horizontal(middle),
};

const lit: Record<'h' | 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9, Segment[]> = {
    h: ['b', 'c', 'e', 'f', 'g'],
    0: ['a', 'b', 'c', 'd', 'e', 'f'],
    1: ['b', 'c'],
    2: ['a', 'b', 'g', 'e', 'd'],
    3: ['a', 'b', 'g', 'c', 'd'],
    4: ['f', 'g', 'b', 'c'],
    5: ['a', 'f', 'g', 'c', 'd'],
    6: ['a', 'f', 'g', 'e', 'd', 'c'],
    7: ['a', 'b', 'c'],
    8: ['a', 'b', 'c', 'd', 'e', 'f', 'g'],
    9: ['a', 'b', 'c', 'd', 'f', 'g'],
};

/** A newer Heptapod release, shown to Owners and Admins on the resting mark; a security release is more urgent. */
export type MarkUpdate = 'update' | 'security';

/** The digit's colour: red while something is Down, amber while something has Failed, otherwise the ink. */
export type MarkTone = 'down' | 'failed' | null;

/** What is broken now in one colour: Down (red), Failed (amber), or the rest (ink). */
export type MarkGroup = { tone: MarkTone; count: number };

type Frame = { glyph: Segment[]; tone: MarkTone; ms: number };

const digitMs = 700;
/** A dark beat between digits, so 11 reads as two ones. */
const digitGapMs = 150;
const groupGapMs = 600;
const cycleGapMs = 1400;

/**
 * The real count as a sequence: every digit of every non-empty group in its colour, then a pause; 17 Down and 3 Failed
 * show a red 1 and 7, then an amber 3. One group below 10 is a single still frame.
 */
export function markFrames(groups: MarkGroup[]): Frame[] {
    const frames: Frame[] = [];
    for (const group of groups.filter(({ count }) => count > 0)) {
        if (frames.length > 0) {
            frames.push({ glyph: [], tone: null, ms: groupGapMs });
        }
        String(group.count)
            .split('')
            .forEach((digit, index) => {
                if (index > 0) {
                    frames.push({ glyph: [], tone: null, ms: digitGapMs });
                }
                frames.push({
                    glyph: lit[Number(digit) as keyof typeof lit],
                    tone: group.tone,
                    ms: digitMs,
                });
            });
    }
    if (frames.length > 1) {
        frames.push({ glyph: [], tone: null, ms: cycleGapMs });
    }
    return frames;
}

export function HeptapodMark({
    groups,
    tone,
    recovered,
    update = null,
}: {
    /** What is broken now (ShellMarkData), per colour; empty when nothing is. */
    groups: MarkGroup[];
    /** The worst colour among the groups; also the colour of the recovered one-shot. */
    tone: MarkTone;
    recovered: boolean;
    update?: MarkUpdate | null;
}) {
    const hidden = useDocumentHidden();
    const reducedMotion = useReducedMotion();
    // Groups arrive as a fresh array on every render; their content is the identity, so the sequence only restarts on a change.
    const key = JSON.stringify(groups);
    const frames = useMemo(
        () => markFrames(JSON.parse(key) as MarkGroup[]),
        [key],
    );
    const frame = useFrame(frames, hidden || reducedMotion);
    const broken = frames.length > 0;
    // Under reduced motion a sequence is replaced by the H in the worst colour; the tooltip names the numbers.
    const still = broken && frames.length > 1 && reducedMotion;
    const glyph = !broken ? lit.h : still ? lit.h : frame.glyph;
    const state = broken ? 'count' : recovered ? 'recovered' : 'still';
    return (
        <svg
            className="hp-mark"
            data-state={state}
            data-tone={(broken && !still ? frame.tone : tone) ?? undefined}
            // Monitoring states win: an update only shows on the resting H.
            data-update={state === 'still' && update ? update : undefined}
            data-paused={hidden ? '' : undefined}
            viewBox="33.5 19.5 53 81"
            aria-hidden="true"
            focusable="false"
        >
            {(Object.keys(segments) as Segment[]).map((key) => (
                <rect
                    key={key}
                    className={`hp-seg hp-${key}`}
                    data-lit={glyph.includes(key) ? '' : undefined}
                    rx={thickness / 2}
                    {...segments[key]}
                />
            ))}
        </svg>
    );
}

/** Steps through the frames; stopped (on the first frame) while paused. Restarts when the frames change. */
function useFrame(frames: Frame[], paused: boolean): Frame {
    const [index, setIndex] = useState(0);
    useEffect(() => setIndex(0), [frames]);
    useEffect(() => {
        if (paused || frames.length < 2) {
            return;
        }
        const timer = window.setTimeout(
            () => setIndex((current) => (current + 1) % frames.length),
            frames[index % frames.length]?.ms ?? digitMs,
        );
        return () => window.clearTimeout(timer);
    }, [frames, index, paused]);
    return frames[index % frames.length] ?? { glyph: lit.h, tone: null, ms: 0 };
}

function useReducedMotion(): boolean {
    const [reduced, setReduced] = useState(
        () =>
            typeof window !== 'undefined' &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    );
    useEffect(() => {
        const query = window.matchMedia('(prefers-reduced-motion: reduce)');
        const update = () => setReduced(query.matches);
        query.addEventListener('change', update);
        return () => query.removeEventListener('change', update);
    }, []);
    return reduced;
}

/** No mark animation runs while the tab is hidden. */
function useDocumentHidden(): boolean {
    const [hidden, setHidden] = useState(
        () => typeof document !== 'undefined' && document.hidden,
    );
    useEffect(() => {
        const update = () => setHidden(document.hidden);
        document.addEventListener('visibilitychange', update);
        return () => document.removeEventListener('visibilitychange', update);
    }, []);
    return hidden;
}
