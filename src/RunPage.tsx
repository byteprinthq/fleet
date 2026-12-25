import { Alert, Button, Dialog, http, Input, PageHeading, PanelLink, Select, Switch, toast, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import { base, refresh, useRun, made, why, type NodeSum, type Run, type Status, type Step } from './api';
import { amount, count, megabytes, type Size } from './amounts';
import { Dot, Field, Frame, history, list, Pages, Pending, Title, useSettled, When, work } from './parts';
import { useWords } from './words';

/** One piece of work: the plan before it begins, then how it goes, then what became of it. */
export default function RunPage() {
    const { t } = useWords();
    const { params } = usePanelLocation() as { params: Record<string, string> };
    const id = Number(params.run);
    const [page, setPage] = useState(1);
    const [status, setStatus] = useState<Status | ''>('');
    const [typed, setTyped] = useState('');
    const q = useSettled(typed);
    const run = useRun(id, page, status, q);
    const draft = run.data?.status === 'draft';
    const show = (next: Status | '') => {
        setStatus(next);
        setPage(1);
    };

    return (
        <Frame title={t('title')} back={draft || !run.data ? { to: list, name: t('title') } : { to: history, name: t('history') }}>
            {!run.data ? (
                <Pending error={run.error} again={() => void run.refetch()} />
            ) : (
                <>
                    <PageHeading title={t(run.data.undo ? 'undo_title' : draft ? 'plan_title' : 'run_title', { what: t(`kind.${run.data.kind}`) })} description={draft ? t('plan_about') : t('made_by', { name: run.data.by })} />
                    {run.error && <Alert type='warning'>{t('lost')}</Alert>}
                    {draft ? <Plan key={run.data.id} run={run.data} /> : <Progress run={run.data} again={() => void run.refetch()} />}
                    <section className='fleetx-steps' aria-label={t('servers')}>
                        <div className='fleetx-steps-top'>
                            <Tabs run={run.data} status={status} onPick={show} />
                            <Input
                                type='search'
                                maxLength={100}
                                value={typed}
                                aria-label={t('search_name')}
                                placeholder={t('search_name')}
                                onChange={(event) => {
                                    setTyped(event.target.value);
                                    setPage(1);
                                }}
                            />
                        </div>
                        {run.data.steps.length === 0 ? (
                            <p className='fleetx-nothing'>{t('none_match')}</p>
                        ) : (
                            <ul className='fleetx-list' aria-busy={run.isPlaceholderData}>
                                {run.data.steps.map((step) => (
                                    <Row key={step.id} run={run.data!} step={step} />
                                ))}
                            </ul>
                        )}
                        <Pages page={run.data.page} pages={run.data.pages} onGo={setPage} />
                    </section>
                </>
            )}
        </Frame>
    );
}

function Tabs({ run, status, onPick }: { run: Run; status: Status | ''; onPick: (status: Status | '') => void }) {
    const { t, locale } = useWords();
    const all: (Status | '')[] = ['', ...(['running', 'waiting', 'done', 'failed', 'left', 'blocked'] as const).filter((one) => run.counts[one] || one === status)];
    const total = Object.values(run.counts).reduce((sum, n) => sum + n, 0);
    return (
        <div className='fleetx-tabs' role='group' aria-label={t('filter.state')}>
            {all.map((one) => (
                <button key={one} type='button' aria-pressed={one === status} onClick={() => onPick(one)}>
                    {one !== '' && <Dot status={run.status === 'draft' && one === 'waiting' ? 'done' : one} />}
                    {t(one === '' ? 'step.all' : run.status === 'draft' && one === 'waiting' ? 'step.planned' : `step.${one}`)}
                    <span className='fleetx-quiet'>{count(one === '' ? total : (run.counts[one] ?? 0), locale)}</span>
                </button>
            ))}
        </div>
    );
}

/** What was asked for, in one line. */
function Asked({ run }: { run: Run }) {
    const { t, locale } = useWords();
    const { input } = run;
    if (run.undo) return <p>{t('undo_about')}</p>;
    const sizes = (['memory', 'cpu', 'disk', 'backups'] as const).flatMap((what) => {
        const one = input[what];
        return one ? [t(one.way === 'to' ? (one.value === 0 && what !== 'backups' ? 'asked.none' : 'asked.to') : one.value > 0 ? 'asked.more' : 'asked.less', { what: t(`size.${what}`), size: amount(what, Math.abs(one.value), locale) })] : [];
    });
    const said = [
        ...(input.names ? [t('asked.nodes', { names: new Intl.ListFormat(locale, { type: 'disjunction' }).format(input.names) })] : []),
        ...(input.same_ports ? [t('asked.same_ports')] : []),
        ...(run.kind === 'move' ? [t(input.start_again ? 'asked.start_again' : 'asked.stay_off')] : []),
        ...(input.ignore_tags ? [t('asked.ignore_tags')] : []),
        ...(run.kind === 'owner' && input.name ? [t('asked.owner', { name: input.name })] : []),
        ...sizes,
        ...(run.kind === 'command' && input.command ? [t('asked.command', { command: input.command })] : []),
        ...(['start', 'stop', 'restart', 'kill', 'command', 'suspend', 'unsuspend', 'reinstall', 'delete'].includes(run.kind) ? [t(`means.${run.kind}`)] : []),
    ];
    return (
        <ul className='fleetx-asked'>
            {said.map((one) => (
                <li key={one}>{one}</li>
            ))}
        </ul>
    );
}

const waits = [0, 10, 60, 360, 1440] as const;

function Plan({ run }: { run: Run }) {
    const { t, locale, dir } = useWords();
    const go = usePanelNavigate();
    const [perNode, setPerNode] = useState(run.per_node);
    const [pause, setPause] = useState(['move', 'reinstall', 'delete'].includes(run.kind));
    const [wait, setWait] = useState(0);
    const [tell, setTell] = useState(false);
    const [asking, setAsking] = useState(false);
    const [typed, setTyped] = useState('');
    const [busy, setBusy] = useState<'begin' | 'again' | 'drop' | null>(null);
    const [wrong, setWrong] = useState<string | null>(null);
    const { can } = run.sums;
    const cannot = run.sums.count - can;
    const slow = ['start', 'stop', 'restart', 'kill', 'move', 'reinstall'].includes(run.kind);
    const act = async (what: typeof busy, doing: () => Promise<unknown>) => {
        if (busy) return;
        setBusy(what);
        setWrong(null);
        try {
            await doing();
            await refresh();
        } catch (error) {
            setWrong(why(error, t));
        }
        setBusy(null);
    };
    const begin = () =>
        act('begin', async () => {
            await http.post(`${base}/runs/${run.id}/begin`, { per_node: perNode, pause_on_fail: pause, wait, tell, sure: ['reinstall', 'delete'].includes(run.kind) ? Number(typed) : undefined });
            setAsking(false);
        });
    const again = () =>
        act('again', async () => {
            const { data } = await http.post(`${base}/runs/${run.id}/again`, {}, { timeout: 120_000 });
            await go(work(made(data), true));
        });
    const drop = () =>
        act('drop', async () => {
            await go(list);
            await http.delete(`${base}/runs/${run.id}`);
        });

    return (
        <div className='fleetx-plan'>
            <section className='fleetx-card'>
                <Asked run={run} />
                <dl className='fleetx-totals'>
                    <div>
                        <dt>
                            <Dot status='done' />
                            {t('goes')}
                        </dt>
                        <dd>{count(can, locale)}</dd>
                    </div>
                    <div>
                        <dt>
                            <Dot status='blocked' />
                            {t('goes_not')}
                        </dt>
                        <dd>{count(cannot, locale)}</dd>
                    </div>
                    {Object.entries(run.sums.sizes).map(([what, [before, after]]) => (
                        <div key={what}>
                            <dt>{t('in_all', { what: t(`size.${what}`) })}</dt>
                            <dd>{t('from_to', { from: amount(what as Size, before, locale), to: amount(what as Size, after, locale) })}</dd>
                        </div>
                    ))}
                </dl>
                <Reasons run={run} />
                {run.sums.nodes.length > 0 && <Nodes nodes={run.sums.nodes} />}
            </section>
            {run.old ? (
                <section className='fleetx-card'>
                    <p>{t('plan_old')}</p>
                    {wrong && <p role='alert' className='fleetx-wrong'>{wrong}</p>}
                    <div className='fleetx-buttons'>
                        <Button isLoading={busy === 'again'} onClick={() => void again()}>
                            {t('plan_again')}
                        </Button>
                    </div>
                </section>
            ) : (
                <section className='fleetx-card fleetx-how'>
                    {can > 0 && (
                        <>
                            <h2>{t('how')}</h2>
                            <div className='fleetx-two'>
                                {slow && (
                                    <Field id='fleetx-per' label={t('per_node')} help={t(run.kind === 'move' ? 'per_node_move' : 'per_node_help')}>
                                        <Select id='fleetx-per' value={perNode} options={[1, 2, 3, 5, 10, 20].map((one) => ({ value: one, label: count(one, locale) }))} onChange={(value) => setPerNode(Number(value))} />
                                    </Field>
                                )}
                                <Field id='fleetx-wait' label={t('begin_when')}>
                                    <Select id='fleetx-wait' value={wait} options={waits.map((one) => ({ value: one, label: t(`wait.m${one}`) }))} onChange={(value) => setWait(Number(value))} />
                                </Field>
                            </div>
                            <Switch checked={pause} label={t('pause_on_fail')} description={t('pause_on_fail_help')} onChange={setPause} />
                            {run.news && <Switch checked={tell} label={t('tell')} description={t('tell_help')} onChange={setTell} />}
                        </>
                    )}
                    {can === 0 && <p>{t('nothing_goes')}</p>}
                    {wrong && !asking && <p role='alert' className='fleetx-wrong'>{wrong}</p>}
                    <div className='fleetx-buttons'>
                        <Button.Text disabled={busy !== null} onClick={() => void drop()}>
                            {t('drop')}
                        </Button.Text>
                        {wrong && !asking && (
                            <Button isSecondary isLoading={busy === 'again'} disabled={busy !== null} onClick={() => void again()}>
                                {t('plan_again')}
                            </Button>
                        )}
                        {can > 0 &&
                            (['reinstall', 'delete', 'kill'].includes(run.kind) ? (
                                <Button.Danger disabled={busy !== null || !run.may} isLoading={busy === 'begin'} onClick={() => (['reinstall', 'delete'].includes(run.kind) ? setAsking(true) : void begin())}>
                                    {t(`go.${run.kind}`, { count: count(can, locale) })}
                                </Button.Danger>
                            ) : (
                                <Button disabled={busy !== null || !run.may} isLoading={busy === 'begin'} onClick={() => void begin()}>
                                    {t(run.undo ? 'go.undo' : `go.${run.kind}`, { count: count(can, locale) })}
                                </Button>
                            ))}
                    </div>
                </section>
            )}
            <Dialog open={asking} onClose={() => setAsking(false)} preventExternalClose={busy !== null} title={<Title>{t(run.kind === 'delete' ? 'sure.delete_title' : 'sure.title', { count: count(can, locale) })}</Title>}>
                <form
                    dir={dir}
                    className='fleetx-form'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (Number(typed) === can) void begin();
                    }}
                >
                    <p>{t(run.kind === 'delete' ? 'sure.delete_about' : 'sure.about')}</p>
                    <Field id='fleetx-sure' label={t('sure.type', { count: can })} wrong={wrong}>
                        <Input id='fleetx-sure' dir='ltr' inputMode='numeric' autoComplete='off' maxLength={6} value={typed} onChange={(event) => setTyped(event.target.value)} />
                    </Field>
                    <Dialog.Footer>
                        <Button.Text disabled={busy !== null} onClick={() => setAsking(false)}>
                            {t('cancel')}
                        </Button.Text>
                        <Button.Danger type='submit' disabled={typed.trim() === '' || Number(typed) !== can} isLoading={busy === 'begin'}>
                            {t(run.kind === 'delete' ? 'sure.delete_go' : 'sure.go')}
                        </Button.Danger>
                    </Dialog.Footer>
                </form>
            </Dialog>
        </div>
    );
}

function Reasons({ run }: { run: Run }) {
    const { t, locale } = useWords();
    const reasons = Object.entries(run.sums.reasons);
    const notes = Object.entries(run.sums.notes);
    if (!reasons.length && !notes.length) return null;
    return (
        <div className='fleetx-two'>
            {reasons.length > 0 && (
                <div>
                    <h2>{t('why_not')}</h2>
                    <ul className='fleetx-reasons'>
                        {reasons.map(([reason, n]) => (
                            <li key={reason}>
                                <span>{t(`short.${reason}`)}</span>
                                <strong>{count(n, locale)}</strong>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {notes.length > 0 && (
                <div>
                    <h2>{t('good_to_know')}</h2>
                    <ul className='fleetx-reasons'>
                        {notes.map(([note, n]) => (
                            <li key={note}>
                                <span>{t(`note.${note}`)}</span>
                                <strong>{count(n, locale)}</strong>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

/** What each node has promised before and after. */
function Nodes({ nodes }: { nodes: NodeSum[] }) {
    const { t, locale } = useWords();
    const bar = (what: 'memory' | 'disk', node: NodeSum) => {
        const [before, after] = node[what];
        const most = node.most[what === 'memory' ? 0 : 1];
        const part = (value: number) => `${Math.min(100, most > 0 ? (value / most) * 100 : 0)}%`;
        return (
            <div className='fleetx-meter'>
                <span>{t(`size.${what}`)}</span>
                <span className='fleetx-track' data-over={after > most || undefined} aria-hidden>
                    <span className='fleetx-fill' style={{ inlineSize: part(Math.min(before, after)) }} />
                    <span className='fleetx-change' data-less={after < before || undefined} style={{ insetInlineStart: part(Math.min(before, after)), inlineSize: `calc(${part(Math.max(before, after))} - ${part(Math.min(before, after))})` }} />
                </span>
                <span className='fleetx-meter-said'>{before === after ? t('of_most', { size: megabytes(after, locale), most: megabytes(most, locale) }) : t('from_to_of', { from: megabytes(before, locale), to: megabytes(after, locale), most: megabytes(most, locale) })}</span>
            </div>
        );
    };
    return (
        <div>
            <h2>{t('nodes')}</h2>
            <ul className='fleetx-nodes'>
                {nodes.map((node) => (
                    <li key={node.id}>
                        <p>
                            <strong>
                                <bdi>{node.name}</bdi>
                            </strong>
                            {!!node.out && <span className='fleetx-quiet'>{t('leaving', { count: count(node.out, locale) })}</span>}
                            {!!node.in && <span className='fleetx-quiet'>{t('arriving', { count: count(node.in, locale) })}</span>}
                            {!!node.servers && <span className='fleetx-quiet'>{t('found', { count: count(node.servers, locale) })}</span>}
                        </p>
                        {bar('memory', node)}
                        {bar('disk', node)}
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Progress({ run, again: look }: { run: Run; again: () => void }) {
    const { t, locale } = useWords();
    const go = usePanelNavigate();
    const [busy, setBusy] = useState<string | null>(null);
    const n = (status: Status) => run.counts[status] ?? 0;
    const total = n('done') + n('failed') + n('left') + n('running') + n('waiting');
    const over = run.status === 'done' || run.status === 'stopped';
    const steer = async (what: 'pause' | 'go' | 'stop' | 'again' | 'undo') => {
        if (busy) return;
        setBusy(what);
        try {
            const { data } = await http.post<{ id?: number }>(`${base}/runs/${run.id}/${what}`, {}, { timeout: 120_000 });
            if (data.id) await go(work(data.id));
            look();
        } catch (error) {
            toast.error(why(error, t));
            look();
        }
        setBusy(null);
    };
    const button = (what: 'pause' | 'go' | 'stop' | 'again' | 'undo', main = false): ReactNode => (
        <Button key={what} isSecondary={!main} disabled={busy !== null || (!run.may && what !== 'pause' && what !== 'stop')} isLoading={busy === what} onClick={() => void steer(what)}>
            {t(`steer.${what}`)}
        </Button>
    );
    const said =
        run.status === 'paused' ? t(`paused.${run.reason ?? 'by_hand'}`)
        : run.status === 'stopping' ? t('stopping_about')
        : run.begin_at ? null
        : run.status === 'running' && run.away.length ? t('away', { names: new Intl.ListFormat(locale).format(run.away) })
        : null;

    return (
        <section className='fleetx-card'>
            <p className='fleetx-state' role='status'>
                <span className='fleetx-dot' data-tone={over ? (n('failed') ? 'bad' : 'good') : run.status === 'paused' ? 'quiet' : 'busy'} aria-hidden />
                <strong>{t(`run.${run.begin_at ? 'planned' : over && n('failed') ? 'done_partly' : run.status}`)}</strong>
                <span className='fleetx-quiet'>{t('ready_of', { ready: count(n('done') + n('failed') + n('left'), locale), count: count(total, locale) })}</span>
            </p>
            <div className='fleetx-progress' role='progressbar' aria-label={t('progress')} aria-valuemin={0} aria-valuemax={total} aria-valuenow={n('done') + n('failed') + n('left')}>
                {(['done', 'failed', 'left', 'running'] as const).map((status) => (n(status) ? <span key={status} data-status={status} style={{ flexGrow: n(status) }} /> : null))}
                {n('waiting') > 0 && <span style={{ flexGrow: n('waiting') }} />}
            </div>
            {said && <p>{said}</p>}
            <Asked run={run} />
            <p className='fleetx-quiet fleetx-times'>
                {run.begin_at ? (
                    <span>
                        {t('begins')} <When at={run.begin_at} />
                    </span>
                ) : (
                    run.started_at && (
                        <span>
                            {t('began')} <When at={run.started_at} />
                        </span>
                    )
                )}
                {run.finished_at && (
                    <span>
                        {t('ended')} <When at={run.finished_at} />
                    </span>
                )}
                {run.goes_by !== run.by && <span>{t('goes_by', { name: run.goes_by })}</span>}
                {run.told !== null && <span>{t(run.told ? 'told' : 'not_told')}</span>}
                {run.undone_by && (
                    <PanelLink destination={work(run.undone_by)} className='fleetx-link'>
                        {t('undone')}
                    </PanelLink>
                )}
                {run.undo_of && (
                    <PanelLink destination={work(run.undo_of)} className='fleetx-link'>
                        {t('undo_of')}
                    </PanelLink>
                )}
            </p>
            <div className='fleetx-buttons'>
                {run.status === 'running' && [button('stop'), button('pause', true)]}
                {run.status === 'paused' && [button('stop'), button('go', true)]}
                {over && ['limits', 'owner'].includes(run.kind) && n('done') > 0 && !run.undone_by && button('undo')}
                {over && n('failed') + n('left') > 0 && button('again', true)}
            </div>
        </section>
    );
}

const notesShown = ['stops', 'ports', 'backups', 'mounts', 'leftover', 'no_limit', 'disk_full', 'memory_full', 'over_node'];

function Row({ run, step }: { run: Run; step: Step }) {
    const { t, locale } = useWords();
    const { before, after } = step;
    const facts = Object.fromEntries(
        Object.entries(step.facts).map(([key, value]) => [key, typeof value === 'number' && /memory|disk/.test(key) ? megabytes(value, locale) : typeof value === 'boolean' ? String(value) : value]),
    ) as Record<string, string | number>;
    const changes: string[] = [];
    if (run.kind === 'move' && before) {
        if (after) {
            changes.push(t('from_to', { from: String(before.node), to: String(after.node) }));
            if (before.address) changes.push(before.address === after.address ? String(after.address) : t('from_to', { from: String(before.address), to: String(after.address) }));
        } else changes.push(t('stands_on', { node: String(before.node) }));
    } else if (run.kind === 'owner' && before && after) changes.push(t('from_to', { from: String(before.name), to: String(after.name) }));
    else if (run.kind === 'limits' && before && after)
        for (const what of Object.keys(after)) {
            const size = (value: unknown) => (value === 0 && what !== 'backups' ? t('no_limit') : amount(what as Size, Number(value), locale));
            changes.push(before[what] === after[what] ? `${t(`size.${what}`)}: ${size(before[what])}` : `${t(`size.${what}`)}: ${t('from_to', { from: size(before[what]), to: size(after[what]) })}`);
        }
    const reason = step.reason ? t(`reason.${step.reason}`, facts) : null;
    const notes = run.status === 'draft' || step.status === 'waiting' ? notesShown.filter((note) => step.notes[note]) : [];

    return (
        <li className='fleetx-step'>
            <span className='fleetx-step-name'>
                {step.there ? (
                    <PanelLink destination={{ to: '/panel/servers/$id', params: { id: String(step.server) } }} className='fleetx-name'>
                        <bdi>{step.name}</bdi>
                    </PanelLink>
                ) : (
                    <bdi>{step.name}</bdi>
                )}
            </span>
            <span className='fleetx-step-state'>
                <Dot status={run.status === 'draft' && step.status === 'waiting' ? 'done' : step.status} />
                {t(run.status === 'draft' && step.status === 'waiting' ? 'step.planned' : step.status === 'running' && step.phase && step.phase !== 'saying' ? `phase.${step.phase}` : `step.${step.status}`)}
                {step.status === 'running' && step.since && <span className='fleetx-quiet'>{t('since', { time: lasting(run.now - step.since, locale) })}</span>}
            </span>
            <span className='fleetx-step-what'>
                {changes.map((one) => (
                    <span key={one}>
                        <bdi>{one}</bdi>
                    </span>
                ))}
                {reason && <span className={step.status === 'failed' ? 'fleetx-wrong' : undefined}>{reason}</span>}
                {step.said && <span className='fleetx-said'><bdi>{step.said}</bdi></span>}
                {step.status === 'running' && step.facts.quiet && <span className='fleetx-wrong'>{t('quiet')}</span>}
                {step.facts.back_on && <span>{t('back_on')}</span>}
                {step.facts.left_off && <span className='fleetx-wrong'>{t('left_off')}</span>}
                {step.reason === 'in_run' && (
                    <PanelLink destination={work(Number(step.facts.run))} className='fleetx-link'>
                        {t('look_there')}
                    </PanelLink>
                )}
                {notes.map((note) => (
                    <span key={note} className='fleetx-quiet'>
                        {t(`tells.${note}`, { count: count(step.notes[note]!, locale), size: megabytes(step.notes[note]!, locale) })}
                    </span>
                ))}
            </span>
        </li>
    );
}

/** 75 seconds become "1:15". */
const lasting = (seconds: number, locale: string): string => {
    const two = new Intl.NumberFormat(locale, { minimumIntegerDigits: 2, useGrouping: false });
    const one = new Intl.NumberFormat(locale, { useGrouping: false });
    const all = Math.max(0, seconds);
    return all >= 3600 ? `${one.format(Math.floor(all / 3600))}:${two.format(Math.floor(all / 60) % 60)}:${two.format(all % 60)}` : `${one.format(Math.floor(all / 60))}:${two.format(all % 60)}`;
};
