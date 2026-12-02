const isPlainObject = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' &&
    value !== null &&
    Object.getPrototypeOf(value) === Object.prototype;

/**
 * `next` with every part that deep-equals its counterpart in `previous` replaced by the previous object, so unchanged
 * rows and series keep their identity across a reload and memoized components skip them. Arrays compare by index.
 * Built for JSON (Inertia props): any other value counts as changed unless it is the same value.
 */
export function replaceEqualDeep<T>(previous: unknown, next: T): T {
    if (Object.is(previous, next)) return previous as T;
    const arrays = Array.isArray(previous) && Array.isArray(next);
    if (!arrays && !(isPlainObject(previous) && isPlainObject(next))) {
        return next;
    }
    const before = previous as Record<string, unknown>;
    const after = next as Record<string, unknown>;
    const keys = Object.keys(after);
    const shared = (arrays ? [] : {}) as Record<string, unknown>;
    let unchanged = keys.length === Object.keys(before).length;
    for (const key of keys) {
        shared[key] = replaceEqualDeep(before[key], after[key]);
        if (shared[key] !== before[key] || !Object.hasOwn(before, key)) {
            unchanged = false;
        }
    }
    return (unchanged ? previous : shared) as T;
}
