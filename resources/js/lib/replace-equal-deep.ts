const isPlainObject = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' &&
    value !== null &&
    Object.getPrototypeOf(value) === Object.prototype;

/**
 * `next` with every part that equals its counterpart in `previous` (Object.is at the leaves) replaced by the previous
 * value, so unchanged rows and series keep their identity across a reload and memoized components skip them. Arrays
 * compare by index. Built for JSON (Inertia props): any other value counts as changed unless it is the same value.
 */
export function replaceEqualDeep<T>(previous: unknown, next: T): T {
    if (Object.is(previous, next)) return previous as T;
    if (Array.isArray(previous) && Array.isArray(next)) {
        const shared = next.map((item, index) =>
            replaceEqualDeep(previous[index], item),
        );
        return (
            shared.length === previous.length &&
            shared.every((item, index) => Object.is(item, previous[index]))
                ? previous
                : shared
        ) as T;
    }
    if (!isPlainObject(previous) || !isPlainObject(next)) return next;
    const keys = Object.keys(next);
    // fromEntries defines own properties, so a JSON key named `__proto__` stays a key.
    const shared = Object.fromEntries(
        keys.map((key) => [
            key,
            replaceEqualDeep(
                Object.hasOwn(previous, key) ? previous[key] : undefined,
                next[key],
            ),
        ]),
    );
    const unchanged =
        keys.length === Object.keys(previous).length &&
        keys.every(
            (key) =>
                Object.hasOwn(previous, key) &&
                Object.is(shared[key], previous[key]),
        );
    return (unchanged ? previous : shared) as T;
}
