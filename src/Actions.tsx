import { Button, Dialog, DropdownMenu, Input, Select, Switch, toast, usePanelNavigate } from '@pterodactyl/sdk';
import { ChevronDown } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { makePlan, power, why, type About, type Chosen, type Kind, type Size } from './api';
import { amount, count, sizes } from './amounts';
import { Person } from './Filters';
import { PutLabels } from './Labels';
import { EndDate } from './EndDate';
import { Field, Title, work } from './parts';
import { useWords } from './words';

type Form = 'command' | 'move' | 'limits' | 'owner' | 'labels' | 'end';

/** The bar for what is chosen. Every button leads to a plan first; nothing happens from here. */
export default function Actions({ about, chosen, many, children }: { about: About; chosen: Chosen; many: number; children: ReactNode }) {
    const { t, locale } = useWords();
    const go = usePanelNavigate();
    const [form, setForm] = useState<Form | null>(null);
    const [busy, setBusy] = useState<Kind | null>(null);
    const [wrong, setWrong] = useState<string | null>(null);
    const may = (kind: Kind) => about.kinds.includes(kind);
    const plan = async (kind: Kind, input: object = {}) => {
        if (busy) return;
        setBusy(kind);
        setWrong(null);
        try {
            await go(work(await makePlan(kind, input, chosen)));
        } catch (error) {
            form ? setWrong(why(error, t)) : toast.error(why(error, t));
        }
        setBusy(null);
    };
    const open = (next: Form | null) => {
        setWrong(null);
        setForm(next);
    };
    const shared = { many: count(many, locale), busy: busy !== null, wrong, onClose: () => open(null) };
    const more = (['kill', 'suspend', 'unsuspend', 'reinstall', 'delete'] as const).filter(may);

    return (
        <>
            {/* Roost keeps what has this name above its own bar at the bottom of a phone. */}
            <section className='fleetx-bar roost-above' aria-label={t('actions')}>
                <div className='fleetx-bar-said'>{children}</div>
                <div className='fleetx-bar-does'>
                    {power
                        .filter((kind) => kind !== 'kill' && may(kind))
                        .map((kind) => (
                            <Button key={kind} isSecondary isLoading={busy === kind} disabled={busy !== null} onClick={() => void plan(kind)}>
                                {t(`do.${kind}`)}
                            </Button>
                        ))}
                    {may('command') && (
                        <Button isSecondary disabled={busy !== null} onClick={() => open('command')}>
                            {t('do.command')}
                        </Button>
                    )}
                    {may('move') && (
                        <Button isSecondary disabled={busy !== null} onClick={() => open('move')}>
                            {t('do.move')}
                        </Button>
                    )}
                    {may('limits') && (
                        <Button isSecondary disabled={busy !== null} onClick={() => open('limits')}>
                            {t('do.limits')}
                        </Button>
                    )}
                    <DropdownMenu
                        triggerClassName='fleetx-menu'
                        triggerContent={
                            <>
                                {t('more')}
                                <ChevronDown size={16} aria-hidden />
                            </>
                        }
                    >
                        <DropdownMenu.Item onClick={() => open('labels')}>{t('do.labels')}</DropdownMenu.Item>
                        {may('suspend') && <DropdownMenu.Item onClick={() => open('end')}>{t('do.end')}</DropdownMenu.Item>}
                        {may('owner') && <DropdownMenu.Item onClick={() => open('owner')}>{t('do.owner')}</DropdownMenu.Item>}
                        {more.map((kind) => (
                            <DropdownMenu.Item key={kind} danger={kind === 'reinstall' || kind === 'kill' || kind === 'delete'} onClick={() => void plan(kind)}>
                                {t(`do.${kind}`)}
                            </DropdownMenu.Item>
                        ))}
                    </DropdownMenu>
                </div>
            </section>
            {form === 'command' && <Command {...shared} onGo={(input) => void plan('command', input)} />}
            {form === 'end' && <EndDate chosen={chosen} many={many} onClose={() => open(null)} />}
            {form === 'move' && <Move {...shared} about={about} onGo={(input) => void plan('move', input)} />}
            {form === 'limits' && <Limits {...shared} onGo={(input) => void plan('limits', input)} />}
            {form === 'owner' && <Owner {...shared} onGo={(input) => void plan('owner', input)} />}
            {form === 'labels' && <PutLabels labels={about.labels} chosen={chosen} many={shared.many} onClose={() => open(null)} />}
        </>
    );
}

interface FormProps {
    many: string;
    busy: boolean;
    wrong: string | null;
    onClose: () => void;
    onGo: (input: object) => void;
}

function Frame({ title, ready, busy, wrong, onClose, onGo, children }: Omit<FormProps, 'many' | 'onGo'> & { title: string; ready: boolean; onGo: () => void; children: ReactNode }) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{title}</Title>}>
            <form
                dir={dir}
                className='fleetx-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (ready && !busy) onGo();
                }}
            >
                {children}
                {wrong && (
                    <p role='alert' className='fleetx-wrong'>
                        {wrong}
                    </p>
                )}
                <p className='fleetx-help'>{t('plan_first')}</p>
                <Dialog.Footer>
                    <Button.Text disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button.Text>
                    <Button type='submit' disabled={!ready} isLoading={busy}>
                        {t('to_plan')}
                    </Button>
                </Dialog.Footer>
            </form>
        </Dialog>
    );
}

/** One line for the console of every chosen server. */
function Command({ many, onGo, ...rest }: FormProps) {
    const { t } = useWords();
    const [command, setCommand] = useState('');
    return (
        <Frame {...rest} title={t('command.title', { count: many })} ready={command.trim() !== ''} onGo={() => onGo({ command: command.trim() })}>
            <Field id='fleetx-command' label={t('command.label')} help={t('command.help')}>
                <Input id='fleetx-command' dir='ltr' autoFocus autoComplete='off' spellCheck={false} maxLength={1000} value={command} onChange={(event) => setCommand(event.target.value)} />
            </Field>
        </Frame>
    );
}

function Move({ about, many, onGo, ...rest }: FormProps & { about: About }) {
    const { t } = useWords();
    const [to, setTo] = useState<number[]>([]);
    const [same, setSame] = useState(false);
    const [again, setAgain] = useState(true);
    const [tags, setTags] = useState(false);
    const nodes = about.nodes;
    return (
        <Frame {...rest} title={t('move.title', { count: many })} ready={to.length > 0} onGo={() => onGo({ to, same_ports: same, start_again: again, ignore_tags: tags })}>
            {nodes.length < 2 && <p className='fleetx-wrong'>{t('move.one_node')}</p>}
            <Field id='fleetx-to' label={t('move.to')} help={t('move.to_help')}>
                <Select id='fleetx-to' multiple value={to} placeholder={t('move.pick')} options={nodes.map((one) => ({ value: one.id, label: one.name, textLabel: one.name, disabled: one.maintenance }))} onChange={(value) => setTo(value.map(Number))} />
            </Field>
            <Switch checked={again} label={t('move.again')} description={t('move.again_help')} onChange={setAgain} />
            <Switch checked={same} label={t('move.same')} description={t('move.same_help')} onChange={setSame} />
            <Switch checked={tags} label={t('move.tags')} description={t('move.tags_help')} onChange={setTags} />
        </Frame>
    );
}

type Way = 'keep' | 'to' | 'more' | 'less';

function Limits({ many, onGo, ...rest }: FormProps) {
    const { t, locale } = useWords();
    const [now, setNow] = useState<Record<string, { way: Way; typed: string }>>({});
    const ways: Way[] = ['keep', 'to', 'more', 'less'];
    const value = (what: string) => {
        const { way = 'keep', typed = '' } = now[what] ?? {};
        return way === 'keep' ? null : /^\d{1,10}$/.test(typed.trim()) ? Number(typed) : undefined;
    };
    const input: Record<string, Size> = {};
    for (const what of sizes) {
        const number = value(what);
        if (typeof number === 'number') input[what] = { way: now[what]!.way === 'to' ? 'to' : 'by', value: now[what]!.way === 'less' ? -number : number };
    }
    const ready = Object.keys(input).length > 0 && sizes.every((what) => value(what) !== undefined) && Object.values(input).every((one) => one.way === 'to' || one.value !== 0);
    return (
        <Frame {...rest} title={t('limits.title', { count: many })} ready={ready} onGo={() => onGo(input)}>
            {sizes.map((what) => {
                const { way = 'keep', typed = '' } = now[what] ?? {};
                const number = value(what);
                const unit = what === 'cpu' ? '%' : what === 'backups' ? '' : 'MB';
                return (
                    <Field key={what} id={`fleetx-size-${what}`} label={t(`size.${what}`)} wrong={typed && number === undefined ? t('limits.number') : null} help={number === 0 && way === 'to' && what !== 'backups' ? t('limits.zero') : typeof number === 'number' && number >= 1024 && unit === 'MB' ? amount(what, number, locale) : undefined}>
                        <div className='fleetx-size'>
                            <Select value={way} options={ways.map((one) => ({ value: one, label: t(`limits.way_${one}`) }))} onChange={(next) => setNow({ ...now, [what]: { way: next as Way, typed } })} />
                            {way !== 'keep' && (
                                <>
                                    <Input id={`fleetx-size-${what}`} dir='ltr' inputMode='numeric' maxLength={10} value={typed} onChange={(event) => setNow({ ...now, [what]: { way, typed: event.target.value } })} />
                                    <span>{unit}</span>
                                </>
                            )}
                        </div>
                    </Field>
                );
            })}
        </Frame>
    );
}

function Owner({ many, onGo, ...rest }: FormProps) {
    const { t } = useWords();
    const [person, setPerson] = useState<number>();
    return (
        <Frame {...rest} title={t('owner.title', { count: many })} ready={person !== undefined} onGo={() => onGo({ user_id: person })}>
            <Field id='fleetx-new-owner' label={t('owner.to')} help={t('owner.help')}>
                <Person id='fleetx-new-owner' value={person} placeholder={t('owner.pick')} onChange={setPerson} />
            </Field>
        </Frame>
    );
}
