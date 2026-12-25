import { Button, Dialog, DropdownMenu, http, Input, Switch, toast } from '@pterodactyl/sdk';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { read } from './address';
import { asked, base, refresh, why, type Filter, type View } from './api';
import { Field, Title } from './parts';
import { useWords } from './words';

/** Filters under a name: one press instead of six. */
export function Views({ views, filter, onOpen }: { views: View[]; filter: Filter; onOpen: (filter: Filter) => void }) {
    const { t, dir } = useWords();
    const [saving, setSaving] = useState(false);
    const [removing, setRemoving] = useState<View | null>(null);
    const [busy, setBusy] = useState(false);
    const now = JSON.stringify(asked(filter));
    const open = views.find((one) => JSON.stringify(asked(read(one.filter as Record<string, unknown>))) === now);
    const remove = async () => {
        setBusy(true);
        try {
            await http.delete(`${base}/views/${removing!.id}`);
            await refresh();
            setRemoving(null);
        } catch (error) {
            toast.error(why(error, t));
        }
        setBusy(false);
    };
    return (
        <>
            <DropdownMenu
                triggerClassName='fleetx-menu'
                triggerContent={
                    <>
                        <span className='fleetx-cut'>{open ? open.name : t('views.title')}</span>
                        <ChevronDown size={16} aria-hidden />
                    </>
                }
            >
                {views.map((one) => (
                    <DropdownMenu.Item key={one.id} checked={open?.id === one.id} description={one.shared ? t('views.shared_by') : undefined} onClick={() => onOpen(read(one.filter as Record<string, unknown>))}>
                        <bdi>{one.name}</bdi>
                    </DropdownMenu.Item>
                ))}
                {views.length === 0 && <p className='fleetx-menu-empty' dir={dir}>{t('views.none')}</p>}
                <DropdownMenu.Item onClick={() => setSaving(true)}>{t('views.save')}</DropdownMenu.Item>
                {open?.mine && (
                    <DropdownMenu.Item danger onClick={() => setRemoving(open)}>
                        {t('views.remove')}
                    </DropdownMenu.Item>
                )}
            </DropdownMenu>
            {saving && <Save filter={filter} views={views} onClose={() => setSaving(false)} />}
            <Dialog open={removing !== null} onClose={() => setRemoving(null)} title={<Title>{t('views.remove_ask', { name: removing?.name ?? '' })}</Title>}>
                <p dir={dir}>{t('views.remove_about')}</p>
                <Dialog.Footer>
                    <Button.Text onClick={() => setRemoving(null)}>{t('cancel')}</Button.Text>
                    <Button.Danger isLoading={busy} onClick={() => void remove()}>
                        {t('delete')}
                    </Button.Danger>
                </Dialog.Footer>
            </Dialog>
        </>
    );
}

function Save({ filter, views, onClose }: { filter: Filter; views: View[]; onClose: () => void }) {
    const { t, dir } = useWords();
    const [name, setName] = useState('');
    const [shared, setShared] = useState(false);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<string | null>(null);
    const save = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/views`, { name: name.trim(), shared, filter: asked(filter) });
            await refresh();
            onClose();
        } catch (error) {
            setWrong(why(error, t));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('views.save')}</Title>}>
            <form
                dir={dir}
                className='fleetx-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (name.trim() && !busy) void save();
                }}
            >
                <Field id='fleetx-view' label={t('name')} wrong={wrong} help={views.some((one) => one.mine && one.name === name.trim()) ? t('views.again') : undefined}>
                    <Input id='fleetx-view' autoFocus maxLength={60} value={name} onChange={(event) => setName(event.target.value)} />
                </Field>
                <Switch checked={shared} label={t('views.shared')} description={t('views.shared_about')} onChange={setShared} />
                <Dialog.Footer>
                    <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                    <Button type='submit' disabled={!name.trim()} isLoading={busy}>
                        {t('save')}
                    </Button>
                </Dialog.Footer>
            </form>
        </Dialog>
    );
}
