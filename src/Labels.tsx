import { Button, Dialog, http, Input, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { asked, base, colours, refresh, why, type Chosen, type Label } from './api';
import { Field, Tag, Title } from './parts';
import { useWords } from './words';

/** Make, rename, colour and delete labels. */
export function LabelsDialog({ labels, onClose }: { labels: Label[]; onClose: () => void }) {
    const { t, dir } = useWords();
    const [now, setNow] = useState<Partial<Label> | null>(labels.length ? null : { name: '', colour: 'primary' });
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<string | null>(null);
    const open = (label: Partial<Label> | null) => {
        setNow(label);
        setWrong(null);
        setRemoving(false);
    };
    const run = async (work: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await work();
            await refresh();
            open(null);
        } catch (error) {
            setWrong(why(error, t));
        }
        setBusy(false);
    };
    const save = () => run(() => (now?.id ? http.put(`${base}/labels/${now.id}`, { name: now.name?.trim(), colour: now.colour }) : http.post(`${base}/labels`, { name: now?.name?.trim(), colour: now?.colour })));

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t(now?.id ? 'labels.change' : now ? 'labels.new' : 'labels.title')}</Title>}>
            <div dir={dir} className='fleetx-form'>
                {!now ? (
                    <>
                        <ul className='fleetx-labels'>
                            {labels.map((one) => (
                                <li key={one.id}>
                                    <button type='button' onClick={() => open(one)}>
                                        <Tag label={one} />
                                        <span className='fleetx-quiet'>{t('found', { count: one.servers })}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                        <Dialog.Footer>
                            <Button.Text onClick={onClose}>{t('close')}</Button.Text>
                            <Button onClick={() => open({ name: '', colour: colours[labels.length % (colours.length - 1)] })}>{t('labels.new')}</Button>
                        </Dialog.Footer>
                    </>
                ) : (
                    <form
                        className='fleetx-form'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (now.name?.trim() && !busy) void save();
                        }}
                    >
                        <Field id='fleetx-name' label={t('name')} wrong={wrong}>
                            <Input id='fleetx-name' autoFocus maxLength={40} value={now.name ?? ''} onChange={(event) => setNow({ ...now, name: event.target.value })} />
                        </Field>
                        <fieldset className='fleetx-colours'>
                            <legend>{t('labels.colour')}</legend>
                            {colours.map((one) => (
                                <label key={one} data-on={now.colour === one || undefined}>
                                    <input type='radio' name='fleetx-colour' checked={now.colour === one} onChange={() => setNow({ ...now, colour: one })} aria-label={t(`colour.${one}`)} />
                                    <Tag label={{ name: now.name?.trim() || t('labels.sample'), colour: one }} />
                                </label>
                            ))}
                        </fieldset>
                        {removing && <p className='fleetx-wrong'>{t('labels.delete_ask', { count: now.servers ?? 0 })}</p>}
                        <Dialog.Footer>
                            {now.id && (
                                <Button.Danger className='fleetx-first' disabled={busy} onClick={() => (removing ? void run(() => http.delete(`${base}/labels/${now.id}`)) : setRemoving(true))}>
                                    {t(removing ? 'labels.delete_sure' : 'delete')}
                                </Button.Danger>
                            )}
                            <Button.Text onClick={() => (labels.length ? open(null) : onClose())}>{t(labels.length ? 'go_back' : 'cancel')}</Button.Text>
                            <Button type='submit' disabled={!now.name?.trim()} isLoading={busy}>
                                {t('save')}
                            </Button>
                        </Dialog.Footer>
                    </form>
                )}
            </div>
        </Dialog>
    );
}

/** Labels for the chosen servers: put on, take off, or leave as it is. */
export function PutLabels({ labels, chosen, many, onClose }: { labels: Label[]; chosen: Chosen; many: string; onClose: () => void }) {
    const { t, dir } = useWords();
    const [what, setWhat] = useState<Record<number, 'on' | 'off'>>({});
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<string | null>(null);
    const of = (way: 'on' | 'off') => Object.entries(what).flatMap(([id, one]) => (one === way ? [Number(id)] : []));
    const save = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/labelled`, { on: of('on'), off: of('off'), ...('filter' in chosen ? { ...chosen, filter: asked(chosen.filter) } : chosen) });
            await refresh();
            toast.success(t('labels.done'));
            onClose();
        } catch (error) {
            setWrong(why(error, t));
            setBusy(false);
        }
    };
    if (labels.length === 0) return <LabelsDialog labels={labels} onClose={onClose} />;
    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('labels.put', { count: many })}</Title>}>
            <div dir={dir} className='fleetx-form'>
                <ul className='fleetx-puts'>
                    {labels.map((one) => (
                        <li key={one.id}>
                            <Tag label={one} />
                            <span role='radiogroup' aria-label={one.name} className='fleetx-ways'>
                                {(['keep', 'on', 'off'] as const).map((way) => (
                                    <label key={way} data-on={(what[one.id] ?? 'keep') === way || undefined}>
                                        <input type='radio' name={`fleetx-put-${one.id}`} checked={(what[one.id] ?? 'keep') === way} onChange={() => setWhat(({ [one.id]: _, ...rest }) => (way === 'keep' ? rest : { ...rest, [one.id]: way }))} />
                                        {t(`labels.way_${way}`)}
                                    </label>
                                ))}
                            </span>
                        </li>
                    ))}
                </ul>
                {wrong && (
                    <p role='alert' className='fleetx-wrong'>
                        {wrong}
                    </p>
                )}
                <Dialog.Footer>
                    <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                    <Button disabled={Object.keys(what).length === 0} isLoading={busy} onClick={() => void save()}>
                        {t('save')}
                    </Button>
                </Dialog.Footer>
            </div>
        </Dialog>
    );
}
