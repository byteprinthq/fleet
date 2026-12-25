import { Alert, Button, Checkbox, Input, PageHeading, PanelLink } from '@pterodactyl/sdk';
import { useEffect, useMemo, useState } from 'react';
import { useFilter } from './address';
import { useAbout, useServers, useStates, why, type Chosen, type Live, type Page, type Server } from './api';
import { count, megabytes } from './amounts';
import Actions from './Actions';
import { Filters } from './Filters';
import { LabelsDialog } from './Labels';
import { Doing, ends, Frame, history, Pages, Pending, Tag, useSettled, work } from './parts';
import { Views } from './Views';
import { useWords } from './words';

/** What is chosen: single servers, or all that match without some. Kept while other pages are open, so that the way back loses nothing. */
type Picked = { all: boolean; ids: Set<number>; filter: string };
let kept: Picked = { all: false, ids: new Set(), filter: '' };

export default function Main() {
    const { t, locale } = useWords();
    const { filter, page, go } = useFilter();
    const about = useAbout();
    const servers = useServers(filter, page);
    const ids = useMemo(() => servers.data?.servers.map((one) => one.id) ?? [], [servers.data]);
    const live = useStates(ids);
    const [picked, setPicked] = useState(kept);
    const [labels, setLabels] = useState(false);
    // Order and groups do not change what matches.
    const matching = JSON.stringify({ ...filter, sort: undefined, down: undefined, group: undefined });
    const all = picked.all && picked.filter === matching;
    const pick = (next: Picked) => {
        kept = next;
        setPicked(next);
    };
    useEffect(() => {
        // "All that match" belongs to these filters only.
        if (picked.all && picked.filter !== matching) pick({ all: false, ids: new Set(), filter: '' });
    }, [matching, picked]);

    const has = (id: number) => (all ? !picked.ids.has(id) : picked.ids.has(id));
    const put = (some: number[], on: boolean) => {
        const next = new Set(picked.ids);
        some.forEach((id) => (on === all ? next.delete(id) : next.add(id)));
        pick({ ...picked, ids: next });
    };
    const total = servers.data?.count ?? 0;
    const chosen = all ? Math.max(0, total - picked.ids.size) : picked.ids.size;
    const target: Chosen = all ? { filter, except: [...picked.ids] } : { ids: [...picked.ids] };
    const none = () => pick({ all: false, ids: new Set(), filter: '' });
    const filtered = matching !== '{}';

    return (
        <Frame title={t('title')}>
            <div className='fleetx-head'>
                <PageHeading title={t('title')} description={t('about')} />
                <PanelLink destination={ends} className='fleetx-link'>
                    {t('ends.title')}
                </PanelLink>
                <PanelLink destination={history} className='fleetx-link'>
                    {t('history')}
                </PanelLink>
            </div>
            {about.data?.running.map((one) => (
                <PanelLink key={one.id} destination={work(one.id)} className='fleetx-going'>
                    <span className='fleetx-dot' data-tone={one.status === 'paused' ? 'quiet' : 'busy'} aria-hidden />
                    <strong>{t(`kind.${one.kind}`)}</strong>
                    <span>{t(`run.${one.begin_at ? 'planned' : one.status}`)}</span>
                    <span className='fleetx-quiet'>{t('ready_of', { ready: count((one.counts.done ?? 0) + (one.counts.failed ?? 0) + (one.counts.left ?? 0), locale), count: count(Object.entries(one.counts).reduce((sum, [status, n]) => sum + (status === 'blocked' ? 0 : n), 0), locale) })}</span>
                </PanelLink>
            ))}
            {!about.data ? (
                <Pending error={about.error} again={() => void about.refetch()} />
            ) : (
                <>
                    <Search value={filter.q ?? ''} onChange={(q) => go({ ...filter, q: q || undefined })}>
                        <Views views={about.data.views} filter={filter} onOpen={(next) => go(next)} />
                        <Button isSecondary onClick={() => setLabels(true)}>
                            {t('labels.title')}
                        </Button>
                    </Search>
                    <Filters about={about.data} filter={filter} onChange={(next) => go(next)} />
                    {!servers.data ? (
                        <Pending error={servers.error} again={() => void servers.refetch()} />
                    ) : (
                        <>
                            {servers.error && <Alert type='warning'>{t('old_list')} {why(servers.error, t)}</Alert>}
                            {live.error && (
                                <div className='fleetx-problem' role='alert'>
                                    <p>
                                        {t('no_states')} {why(live.error, t)}
                                    </p>
                                    <Button isSecondary isLoading={live.isFetching} onClick={() => void live.refetch()}>
                                        {t('again')}
                                    </Button>
                                </div>
                            )}
                            <p className='fleetx-sum' role='status'>
                                <strong>{t('found', { count: count(total, locale) })}</strong>
                                <span className='fleetx-quiet'>{t('sum', { memory: megabytes(servers.data.memory, locale), disk: megabytes(servers.data.disk, locale) })}</span>
                                {filtered && (
                                    <button type='button' className='fleetx-link' onClick={() => go({ sort: filter.sort, down: filter.down, group: filter.group })}>
                                        {t('all_again')}
                                    </button>
                                )}
                            </p>
                            {servers.data.servers.length === 0 ? (
                                <div className='fleetx-empty'>
                                    <h2>{t(filtered ? 'none_match' : 'none')}</h2>
                                    <p>{t(filtered ? 'none_match_about' : 'none_about')}</p>
                                </div>
                            ) : (
                                <Table data={servers.data} live={live.data} failed={!!live.error} labels={about.data.labels} busy={servers.isPlaceholderData} has={has} onPut={put} grouped={!!filter.group} />
                            )}
                            <Pages page={servers.data.page} pages={servers.data.pages} onGo={(next) => go(filter, next)} />
                        </>
                    )}
                    {chosen > 0 && (
                        <Actions about={about.data} chosen={target} many={chosen}>
                            <strong role='status'>{t('chosen', { count: count(chosen, locale) })}</strong>
                            {!all && total > chosen && (
                                <button type='button' className='fleetx-link' onClick={() => pick({ all: true, ids: new Set(), filter: matching })}>
                                    {t('choose_all', { count: count(total, locale) })}
                                </button>
                            )}
                            <button type='button' className='fleetx-link' onClick={none}>
                                {t('choose_none')}
                            </button>
                        </Actions>
                    )}
                    {labels && <LabelsDialog labels={about.data.labels} onClose={() => setLabels(false)} />}
                </>
            )}
        </Frame>
    );
}

function Search({ value, onChange, children }: { value: string; onChange: (value: string) => void; children: React.ReactNode }) {
    const { t } = useWords();
    const [typed, setTyped] = useState(value);
    const settled = useSettled(typed);
    const [said, setSaid] = useState(value);
    // Changed from outside, by a view or the back button.
    if (value !== said) {
        setSaid(value);
        setTyped(value);
    }
    useEffect(() => {
        if (settled === typed && settled.trim() !== said) {
            setSaid(settled.trim());
            onChange(settled.trim());
        }
    }, [settled]); // eslint-disable-line react-hooks/exhaustive-deps
    return (
        <div className='fleetx-search'>
            <Input type='search' maxLength={200} value={typed} aria-label={t('search')} placeholder={t('search')} onChange={(event) => setTyped(event.target.value)} />
            {children}
        </div>
    );
}

function Table({ data, live, failed, labels, busy, has, onPut, grouped }: { data: Page; live?: Live; failed: boolean; labels: Parameters<typeof LabelsDialog>[0]['labels']; busy: boolean; has: (id: number) => boolean; onPut: (ids: number[], on: boolean) => void; grouped: boolean }) {
    const { t, locale } = useWords();
    const [last, setLast] = useState<number | null>(null);
    const names = useMemo(() => new Map(labels.map((one) => [one.id, one])), [labels]);
    const ids = data.servers.map((one) => one.id);
    const on = ids.filter(has).length;
    const toggle = (n: number, checked: boolean, stretch: boolean) => {
        // With Shift: everything between the last one and this one.
        const from = stretch && last !== null ? Math.min(last, n) : n;
        const to = stretch && last !== null ? Math.max(last, n) : n;
        onPut(ids.slice(from, to + 1), checked);
        setLast(n);
    };
    const use = (used: number | null | undefined, limit: number) => (
        <>
            {used === null || used === undefined ? null : <span>{megabytes(used / 1048576, locale)}</span>}
            <span className='fleetx-quiet'>{limit === 0 ? t('no_limit') : used === null || used === undefined ? megabytes(limit, locale) : t('of', { size: megabytes(limit, locale) })}</span>
        </>
    );

    return (
        <div className='fleetx-table' role='table' aria-label={t('servers')} aria-busy={busy}>
            <div role='row' className='fleetx-row fleetx-top'>
                <span role='columnheader' className='fleetx-check'>
                    <Checkbox checked={on === ids.length} indeterminate={on > 0 && on < ids.length} aria-label={t('choose_page')} onChange={(checked) => onPut(ids, checked)} />
                </span>
                {['name', 'state', 'node', 'game', 'memory', 'cpu', 'disk'].map((one) => (
                    <span role='columnheader' key={one} data-of={one}>
                        {t(`column.${one}`)}
                    </span>
                ))}
            </div>
            {data.servers.map((one, n) => {
                const group = grouped && one.group !== data.servers[n - 1]?.group ? data.groups.find((group) => group.key === one.group) : null;
                return (
                    <div key={one.id} role='rowgroup'>
                        {group && (
                            <div role='row' className='fleetx-group'>
                                <strong role='cell'>
                                    <bdi>{group.name ?? t('labels.without')}</bdi>
                                </strong>
                                <span role='cell' className='fleetx-quiet'>
                                    {t('found', { count: count(group.servers, locale) })}
                                </span>
                                <span role='cell' className='fleetx-quiet'>
                                    {t('sum', { memory: megabytes(group.memory, locale), disk: megabytes(group.disk, locale) })}
                                </span>
                            </div>
                        )}
                        <Row server={one} live={live?.[one.id]} failed={failed} on={has(one.id)} onToggle={(checked, stretch) => toggle(n, checked, stretch)} use={use} tags={one.labels.flatMap((id) => names.get(id) ?? [])} />
                    </div>
                );
            })}
        </div>
    );
}

function Row({ server, live, failed, on, onToggle, use, tags }: { server: Server; live?: Live[string]; failed: boolean; on: boolean; onToggle: (on: boolean, stretch: boolean) => void; use: (used: number | null | undefined, limit: number) => React.ReactNode; tags: { id: number; name: string; colour: string }[] }) {
    const { t, locale } = useWords();
    const percent = (value: number) => new Intl.NumberFormat(locale, { style: 'percent' }).format(value / 100);
    return (
        <div role='row' className='fleetx-row' data-on={on || undefined}>
            <span role='cell' className='fleetx-check' onClickCapture={(event) => event.shiftKey && window.getSelection()?.removeAllRanges()}>
                <Checkbox checked={on} aria-label={t('choose_one', { name: server.name })} onClick={(event) => event.shiftKey && (event.preventDefault(), onToggle(!on, true))} onChange={(checked) => onToggle(checked, false)} />
            </span>
            <span role='cell' data-of='name'>
                <PanelLink destination={{ to: '/panel/servers/$id', params: { id: String(server.id) } }} className='fleetx-name'>
                    <bdi>{server.name}</bdi>
                </PanelLink>
                <span className='fleetx-quiet fleetx-under'>
                    <bdi>{server.owner}</bdi>
                    {server.address && <bdi dir='ltr'>{server.address}</bdi>}
                </span>
                {tags.length > 0 && (
                    <span className='fleetx-tags'>
                        {tags.map((tag) => (
                            <Tag key={tag.id} label={tag} />
                        ))}
                    </span>
                )}
            </span>
            <span role='cell' data-of='state'>
                {live || failed || server.status !== 'unknown' ? <Doing state={live?.state ?? server.status} /> : <span className='fleetx-wait' aria-label={t('looking')} />}
            </span>
            <span role='cell' data-of='node'>
                <bdi>{server.node}</bdi>
            </span>
            <span role='cell' data-of='game'>
                <bdi>{server.game}</bdi>
            </span>
            <span role='cell' data-of='memory'>
                {use(live?.memory, server.memory)}
            </span>
            <span role='cell' data-of='cpu'>
                {typeof live?.cpu === 'number' && <span>{percent(live.cpu)}</span>}
                <span className='fleetx-quiet'>{server.cpu === 0 ? t('no_limit') : typeof live?.cpu === 'number' ? t('of', { size: percent(server.cpu) }) : percent(server.cpu)}</span>
            </span>
            <span role='cell' data-of='disk'>
                {use(live?.disk, server.disk)}
            </span>
        </div>
    );
}

