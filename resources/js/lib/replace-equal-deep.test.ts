import { expect, it } from 'vitest';
import { replaceEqualDeep } from './replace-equal-deep';

const rows = () => [
    { id: 1, state: 'ok', checks: [{ key: 'uptime', state: 'ok' }] },
    { id: 2, state: 'ok', checks: [{ key: 'uptime', state: 'ok' }] },
];

it('keeps unchanged rows and returns a new object for a row with a changed nested value', () => {
    const previous = rows();
    const next = rows();
    next[1]!.checks[0]!.state = 'down';

    const shared = replaceEqualDeep(previous, next);

    expect(shared).toEqual(next);
    expect(shared).not.toBe(previous);
    expect(shared[0]).toBe(previous[0]);
    expect(shared[1]).not.toBe(previous[1]);
    expect(shared[1]!.checks[0]!.state).toBe('down');
});

it('returns the previous value itself when everything is equal', () => {
    const previous = { sites: rows(), total: 2 };

    expect(replaceEqualDeep(previous, { sites: rows(), total: 2 })).toBe(
        previous,
    );
});

it('treats added, removed and reordered entries as changes', () => {
    const previous = rows();

    const longer = replaceEqualDeep(previous, [
        ...rows(),
        { ...rows()[0]!, id: 3 },
    ]);
    expect(longer).not.toBe(previous);
    expect(longer[0]).toBe(previous[0]);
    expect(longer).toHaveLength(3);

    const reordered = replaceEqualDeep(previous, rows().toReversed());
    expect(reordered[0]).toEqual(previous[1]);
    expect(reordered[0]).not.toBe(previous[0]);

    const fewerKeys = replaceEqualDeep({ a: 1, b: 2 }, { a: 1 });
    expect(fewerKeys).toEqual({ a: 1 });

    expect(replaceEqualDeep({ a: null }, { a: 0 })).toEqual({ a: 0 });
    expect(replaceEqualDeep(undefined, rows())).toEqual(rows());
});

it('takes an incoming -0 over a previous 0', () => {
    const zero = { row: { value: 0 } };

    const negative = replaceEqualDeep(zero, { row: { value: -0 } });

    expect(Object.is(negative.row.value, -0)).toBe(true);
    expect(negative).not.toBe(zero);
});

it('keeps the previous object when a nested value is NaN on both sides', () => {
    const previous = { row: { value: NaN } };

    expect(replaceEqualDeep(previous, { row: { value: NaN } })).toBe(previous);
});

it('keeps a JSON key named __proto__ as an own key when a sibling changes', () => {
    const previous = JSON.parse('{"__proto__": {"a": 1}, "b": 1}') as Record<
        string,
        unknown
    >;
    const next = JSON.parse('{"__proto__": {"a": 1}, "b": 2}') as Record<
        string,
        unknown
    >;

    const shared = replaceEqualDeep(previous, next);

    expect(Object.hasOwn(shared, '__proto__')).toBe(true);
    expect(Object.getPrototypeOf(shared)).toBe(Object.prototype);
    expect(shared['__proto__']).toBe(previous['__proto__']);
    expect(shared.b).toBe(2);
});
