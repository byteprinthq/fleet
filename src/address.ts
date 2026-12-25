import { usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useCallback, useMemo } from 'react';
import { groups, sorts, states, type Filter } from './api';

const numbers = (value: unknown): number[] => (Array.isArray(value) ? value : value === undefined || value === '' ? [] : [value]).map(Number).filter((one) => Number.isInteger(one) && one >= 0);
const one = <T extends string>(value: unknown, of: readonly T[]): T | undefined => of.find((name) => name === value);

/** Whatever stands in the address or in a kept view: only what a filter knows is taken. */
export function read(from: Record<string, unknown>): Filter {
    const filter: Filter = {};
    if (from.q !== undefined && from.q !== '') filter.q = String(from.q).slice(0, 200);
    for (const key of ['node', 'game', 'label'] as const) if (numbers(from[key]).length) filter[key] = numbers(from[key]);
    const wanted = Array.isArray(from.state) ? from.state : [from.state];
    const known = states.filter((state) => wanted.includes(state));
    if (known.length) filter.state = known;
    const owner = numbers(from.owner)[0];
    if (owner) filter.owner = owner;
    if (one(from.sort, sorts)) filter.sort = one(from.sort, sorts);
    if ([true, 1, '1', 'true'].includes(from.down as never)) filter.down = true;
    if (one(from.group, groups)) filter.group = one(from.group, groups);
    return filter;
}

/** Filters live in the address: the browser's back button, a reload and a link to somebody else all work. */
export function useFilter() {
    const { search } = usePanelLocation();
    const navigate = usePanelNavigate();
    const key = JSON.stringify(search);
    const filter = useMemo(() => read(JSON.parse(key) as Record<string, unknown>), [key]);
    const page = Math.max(1, Number((search as Record<string, unknown>).page) || 1);
    const go = useCallback((next: Filter, to = 1) => void navigate({ extension: 'fleet', screen: 'main', search: { ...next, page: to > 1 ? to : undefined } as never, replace: true }), [navigate]);
    return { filter, page, go };
}
