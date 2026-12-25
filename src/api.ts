import { http, httpErrorToHuman, queryClient } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';

export const base = '/api/admin/extensions/fleet';

export const power = ['start', 'stop', 'restart', 'kill'] as const;
export type Kind = (typeof power)[number] | 'command' | 'move' | 'limits' | 'suspend' | 'unsuspend' | 'reinstall' | 'owner' | 'delete';
export const states = ['running', 'starting', 'stopping', 'offline', 'unknown', 'suspended', 'installing', 'failed', 'restoring', 'moving'] as const;
export type State = (typeof states)[number];
export const sorts = ['name', 'node', 'game', 'owner', 'created', 'memory', 'cpu', 'disk', 'memory_use', 'cpu_use', 'disk_use'] as const;
export const groups = ['node', 'game', 'owner', 'label'] as const;
export const colours = ['primary', 'success', 'warning', 'destructive', 'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5', 'plain'] as const;

export interface Filter {
    q?: string;
    node?: number[];
    game?: number[];
    label?: number[];
    state?: State[];
    owner?: number;
    sort?: (typeof sorts)[number];
    down?: boolean;
    group?: (typeof groups)[number];
}

export interface Label {
    id: number;
    name: string;
    colour: string;
    servers: number;
}

export interface Named {
    id: number;
    name: string;
    servers: number;
    maintenance?: boolean;
}

export interface View {
    id: number;
    name: string;
    shared: boolean;
    mine: boolean;
    filter: Filter;
}

export type Counts = Partial<Record<Status, number>>;
export type Status = 'blocked' | 'waiting' | 'running' | 'done' | 'failed' | 'left';

export interface Line {
    id: number;
    kind: Kind;
    status: 'draft' | 'running' | 'paused' | 'stopping' | 'stopped' | 'done';
    reason: string | null;
    by: string;
    goes_by: string;
    counts: Counts;
    undo: boolean;
    begin_at: number | null;
    made_at: number;
    started_at: number | null;
    finished_at: number | null;
    now: number;
}

export interface About {
    nodes: Named[];
    games: Named[];
    labels: Label[];
    views: View[];
    kinds: Kind[];
    running: Line[];
    news: boolean;
}

export interface Server {
    id: number;
    uuid: string;
    name: string;
    node: string;
    node_id: number;
    game: string;
    owner: string;
    owner_id: number;
    status: State;
    memory: number;
    cpu: number;
    disk: number;
    backups: number;
    address: string | null;
    group: string;
    labels: number[];
}

export interface Page {
    count: number;
    pages: number;
    page: number;
    memory: number;
    disk: number;
    groups: { key: string; name: string | null; servers: number; memory: number; disk: number }[];
    servers: Server[];
}

export type Live = Record<string, { state: State; memory: number | null; cpu: number | null; disk: number | null }>;

export interface NodeSum {
    id: number;
    name: string;
    in?: number;
    out?: number;
    servers?: number;
    memory: [number, number];
    disk: [number, number];
    most: [number, number];
}

export interface Step {
    id: number;
    server: number;
    there: boolean;
    name: string;
    status: Status;
    phase: string | null;
    reason: string | null;
    facts: Record<string, string | number | boolean>;
    before: Record<string, string | number | null> | null;
    after: Record<string, string | number | null> | null;
    notes: Record<string, number>;
    said: string | null;
    since: number | null;
    ended: number | null;
}

export type Size = { way: 'to' | 'by'; value: number };

export interface Run extends Line {
    input: { to?: number[]; names?: string[]; same_ports?: boolean; start_again?: boolean; ignore_tags?: boolean; user_id?: number; name?: string; command?: string } & Partial<Record<'memory' | 'cpu' | 'disk' | 'backups', Size>>;
    sums: { count: number; can: number; reasons: Record<string, number>; notes: Record<string, number>; sizes: Record<string, [number, number]>; nodes: NodeSum[] };
    per_node: number;
    pause_on_fail: boolean;
    undo_of: number | null;
    again_of: number | null;
    undone_by: number | null;
    old: boolean;
    may: boolean;
    news: boolean;
    told: boolean | null;
    away: string[];
    count: number;
    page: number;
    pages: number;
    steps: Step[];
}

/** Single servers, or everything that matches without some. */
export type Chosen = { ids: number[] } | { filter: Filter; except: number[] };

/** Empty things are left out, yes and no are 1 and 0: that is how an address says them. */
export const asked = (filter: Filter): Record<string, unknown> =>
    Object.fromEntries(Object.entries(filter).filter(([, value]) => value !== undefined && value !== '' && value !== false && !(Array.isArray(value) && value.length === 0)).map(([key, value]) => [key, value === true ? 1 : value]));

export const useAbout = () => useQuery({ queryKey: ['fleet', 'about'], queryFn: async () => whole<About>((await http.get(`${base}/about`)).data, ['nodes', 'games', 'labels', 'views', 'kinds', 'running']), refetchInterval: 20_000, staleTime: 5000 });

export const useServers = (filter: Filter, page: number) =>
    useQuery({
        queryKey: ['fleet', 'servers', asked(filter), page],
        queryFn: async () => whole<Page>((await http.get(`${base}/servers`, { params: { ...asked(filter), page } })).data, ['servers', 'groups']),
        placeholderData: keepPreviousData,
        refetchInterval: 30_000,
        staleTime: 0,
    });

export const useStates = (ids: number[]) =>
    useQuery({
        queryKey: ['fleet', 'states', ids],
        queryFn: async () => {
            const { data } = await http.get(`${base}/states`, { params: { ids } });
            // PHP says an empty list of states as [].
            return Array.isArray(data) && data.length === 0 ? ({} as Live) : whole<Live>(data);
        },
        enabled: ids.length > 0,
        refetchInterval: 12_000,
        placeholderData: keepPreviousData,
        staleTime: 0,
    });

export const usePeople = (q: string, id?: number) =>
    useQuery({
        queryKey: ['fleet', 'people', q, id],
        queryFn: async () => {
            const { data } = await http.get<{ id: number; name: string; email: string }[]>(`${base}/people`, { params: { q, id } });
            if (!Array.isArray(data)) throw new Odd('odd answer');
            return data;
        },
        placeholderData: keepPreviousData,
    });

export const useRun = (id: number, page: number, status: Status | '', q: string) =>
    useQuery({
        queryKey: ['fleet', 'run', id, page, status, q],
        queryFn: async () => whole<Run>((await http.get(`${base}/runs/${id}`, { params: { page, status: status || undefined, q: q || undefined } })).data, ['steps', 'away'], ['counts', 'sums', 'input']),
        refetchInterval: ({ state: { data } }) => (!data ? false : ['running', 'stopping'].includes(data.status) ? 2000 : data.status === 'paused' ? 5000 : false),
        placeholderData: (before) => (before?.id === id ? before : undefined),
        staleTime: 0,
        retry: (times, error) => (error as { response?: { status?: number } }).response?.status !== 404 && times < 2,
    });

export const useHistory = (page: number) =>
    useQuery({ queryKey: ['fleet', 'history', page], queryFn: async () => whole<{ count: number; pages: number; runs: Line[] }>((await http.get(`${base}/runs`, { params: { page } })).data, ['runs']), placeholderData: keepPreviousData, refetchInterval: 15_000, staleTime: 0 });

export const refresh = () => queryClient.invalidateQueries({ queryKey: ['fleet'] });

/** An answer that is not ours: a page of a proxy, a login form, or something with a part missing. */
export class Odd extends Error {}

/** Only what has the parts the page reads is taken. The rest is an error that can be tried again, instead of a page that breaks. */
function whole<T>(data: unknown, lists: string[] = [], things: string[] = []): T {
    const at = data as Record<string, unknown>;
    const thing = (value: unknown) => typeof value === 'object' && value !== null;
    if (!thing(at) || Array.isArray(at) || !lists.every((key) => Array.isArray(at[key])) || !things.every((key) => thing(at[key]))) throw new Odd('odd answer');
    return data as T;
}

/** What went wrong, in the words of whoever reads it. The panel's own reason where it gave one. */
export function why(error: unknown, t: (key: string, values?: Record<string, string | number>) => string): string {
    const failed = error as { code?: string; response?: { status?: number } } | null;
    const status = failed?.response?.status;
    if (error instanceof Odd) return t('error.odd');
    if (status === 429) return t('error.busy');
    if (status !== undefined && status >= 500) return t('error.server', { status: String(status) });
    if (status === undefined && ['ECONNABORTED', 'ETIMEDOUT', 'ERR_NETWORK'].includes(failed?.code ?? '')) return t('error.away');
    return httpErrorToHuman(error);
}

/** The number of a plan that was just made. An answer without one leads nowhere. */
export function made(data: unknown): number {
    const { id } = whole<{ id?: unknown }>(data);
    if (typeof id !== 'number') throw new Odd('odd answer');
    return id;
}

export const makePlan = async (kind: Kind, input: object, chosen: Chosen): Promise<number> =>
    made((await http.post(`${base}/runs`, { kind, input, ...('filter' in chosen ? { ...chosen, filter: asked(chosen.filter) } : chosen) }, { timeout: 120_000 })).data);
