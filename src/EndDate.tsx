import { Button, Dialog, http, Input, Select, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { asked as said, base, refresh, why, type Chosen } from './api';
import { Field, Title } from './parts';
import { useWords } from './words';

export interface Start {
    ends_at: number;
    grace: number;
    remind: number[];
    delete_after: number | null;
}

const two = (value: number) => String(value).padStart(2, '0');
const day = (at: number) => {
    const date = new Date(at * 1000);
    return `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}`;
};
/** The last second of that day, where the administrator sits. */
const endOf = (value: string) => Math.floor(new Date(`${value}T23:59:59`).getTime() / 1000);
const sent = (chosen: Chosen) => ('filter' in chosen ? { filter: said(chosen.filter), except: chosen.except } : chosen);

/** When the chosen servers end, what comes before and what comes after. Nothing is deleted unless it is chosen here for one server and typed. */
export function EndDate({ chosen, many, start, onClose }: { chosen: Chosen; many: number; start?: Start; onClose: () => void }) {
    const { t, dir } = useWords();
    const [date, setDate] = useState(start ? day(start.ends_at) : '');
    const [grace, setGrace] = useState(String(start?.grace ?? 3));
    const [remind, setRemind] = useState((start?.remind ?? [7, 1]).join(', '));
    const [then, setThen] = useState<'suspend' | 'delete'>(start?.delete_after ? 'delete' : 'suspend');
    const [after, setAfter] = useState(String(start?.delete_after ?? 14));
    const [typed, setTyped] = useState('');
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<string | null>(null);
    const days = remind.split(/[\s,;،]+/).filter(Boolean).map(Number);
    const number = (value: string, from: number) => /^\d{1,3}$/.test(value) && Number(value) >= from && Number(value) <= 365;
    const one = many === 1;
    const deleting = one && then === 'delete';
    const ready = date !== '' && endOf(date) * 1000 > Date.now() && number(grace, 0) && days.length <= 5 && days.every((value) => Number.isInteger(value) && value >= 1 && value <= 365) && (!deleting || (number(after, 1) && typed !== ''));
    const send = async (remove: boolean) => {
        setBusy(true);
        setWrong(null);
        try {
            if (remove) {
                const { data } = await http.post<{ removed: number }>(`${base}/ends/remove`, sent(chosen), { timeout: 120_000 });
                toast.success(t('ends.removed', { count: data.removed }));
            } else {
                const { data } = await http.post<{ set: number; brought_back: number; skipped: { name: string; reason: 'shop' | 'failed' }[] }>(
                    `${base}/ends`,
                    { ...sent(chosen), ends_at: endOf(date), grace: Number(grace), remind: [...new Set(days)], delete_after: deleting ? Number(after) : null, typed: deleting ? typed : null },
                    { timeout: 120_000 }
                );
                toast.success(t('ends.set', { count: data.set }));
                if (data.brought_back) toast.success(t('ends.brought_back', { count: data.brought_back }));
                for (const [reason, key] of [['shop', 'ends.skipped'], ['failed', 'ends.failed']] as const) {
                    const left = data.skipped.filter((server) => server.reason === reason);
                    if (left.length) toast(t(key, { count: left.length, names: left.slice(0, 5).map((server) => server.name).join(', ') }));
                }
            }
            await refresh();
            onClose();
        } catch (error) {
            setWrong(why(error, t));
            setBusy(false);
        }
    };

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('ends.dialog', { count: many })}</Title>}>
            <form
                dir={dir}
                className='fleetx-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (ready && !busy) void send(false);
                }}
            >
                <Field id='fleetx-end' label={t('ends.date')}>
                    <Input id='fleetx-end' type='date' min={day(Date.now() / 1000)} value={date} onChange={(event) => setDate(event.target.value)} />
                </Field>
                <Field id='fleetx-grace' label={t('ends.grace')} help={t('ends.grace_help')}>
                    <Input id='fleetx-grace' dir='ltr' inputMode='numeric' maxLength={3} value={grace} onChange={(event) => setGrace(event.target.value)} />
                </Field>
                <Field id='fleetx-remind' label={t('ends.remind')} help={t('ends.remind_help')}>
                    <Input id='fleetx-remind' dir='ltr' inputMode='numeric' maxLength={30} value={remind} onChange={(event) => setRemind(event.target.value)} />
                </Field>
                <Field id='fleetx-then' label={t('ends.then')} help={one ? undefined : t('ends.only_one')}>
                    <Select id='fleetx-then' disabled={!one} value={one ? then : 'suspend'} onChange={(value) => setThen(value as 'suspend' | 'delete')} options={(['suspend', 'delete'] as const).map((value) => ({ value, label: t(`ends.then_${value}`) }))} />
                </Field>
                {deleting && (
                    <>
                        <Field id='fleetx-after' label={t('ends.after')}>
                            <Input id='fleetx-after' dir='ltr' inputMode='numeric' maxLength={3} value={after} onChange={(event) => setAfter(event.target.value)} />
                        </Field>
                        <Field id='fleetx-typed' label={t('ends.typed')} help={t('ends.typed_help')}>
                            <Input id='fleetx-typed' autoComplete='off' value={typed} maxLength={191} onChange={(event) => setTyped(event.target.value)} />
                        </Field>
                    </>
                )}
                {wrong && (
                    <p role='alert' className='fleetx-wrong'>
                        {wrong}
                    </p>
                )}
                <p className='fleetx-help'>{t('ends.about_dialog')}</p>
                <Dialog.Footer>
                    <Button.Text disabled={busy} onClick={() => void send(true)}>
                        {t('ends.remove')}
                    </Button.Text>
                    <Button.Text disabled={busy} onClick={onClose}>
                        {t('cancel')}
                    </Button.Text>
                    <Button type='submit' disabled={!ready} isLoading={busy}>
                        {t('save')}
                    </Button>
                </Dialog.Footer>
            </form>
        </Dialog>
    );
}
