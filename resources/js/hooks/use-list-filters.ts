import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import {
    filterDefaults,
    filterValues,
    withFilterValues,
    type ListFilters,
} from '@/components/list-filter-bar';
import { useLiveSearch } from '@/hooks/use-live-search';

type Values = Record<string, string | null>;
type Visit = Pick<VisitOptions, 'only' | 'onBeforeUpdate' | 'onCancelToken'> & {
    sort?: string;
};

/**
 * A filtered list's one way to its own URL. Every change visits the list with the filters that differ from their
 * defaults, `filter[key]` when the server reads them nested (`nested`) and flat otherwise, plus the sort; a search
 * types into the bar and visits after a pause (`useLiveSearch`). Changes made before the previous visit answered build
 * on it, so a quick second change never drops the first.
 */
export function useListFilters(
    filters: ListFilters,
    {
        url,
        nested,
        sort,
        only,
    }: { url: string; nested: boolean; sort?: string; only?: string[] },
) {
    const { search, changeSearch, cancelPendingSearch } = useLiveSearch(
        filters.search?.value ?? '',
        (next, options) => visit({ search: next || null }, options),
    );
    const pending = useRef(filterValues(filters));
    useEffect(() => {
        pending.current = filterValues(filters);
    }, [filters]);
    const visit = (changes: Values, options: Visit = {}) => {
        cancelPendingSearch();
        const {
            sort: nextSort = sort,
            only: nextOnly = only,
            ...rest
        } = options;
        const next = {
            ...pending.current,
            ...('search' in filters ? { search: search || null } : {}),
            ...changes,
        };
        pending.current = next;
        const values = Object.fromEntries(
            Object.entries(next).filter(
                ([key, value]) => value && value !== filters[key]?.default,
            ),
        );
        router.get(
            url,
            {
                ...(nested ? { filter: values } : values),
                ...(nextSort === undefined ? {} : { sort: nextSort }),
            },
            {
                ...rest,
                ...(nextOnly === undefined ? {} : { only: nextOnly }),
                preserveState: true,
                preserveScroll: true,
            },
        );
    };
    return {
        /** The filters as the bar shows them, with the search as typed. */
        filters: withFilterValues(filters, { search: search || null }),
        /** The bar's `onChange`: a search waits for a pause in typing, any other filter visits at once. */
        change: (changes: Values) =>
            Object.hasOwn(changes, 'search')
                ? changeSearch(changes.search ?? '')
                : visit(changes),
        clear: () => visit(filterDefaults(filters)),
        visit,
    };
}
