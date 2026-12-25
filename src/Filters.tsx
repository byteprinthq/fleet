import { Button, Select } from '@pterodactyl/sdk';
import { ArrowDownWideNarrow, ArrowUpNarrowWide } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { groups, sorts, states, usePeople, type About, type Filter, why } from './api';
import { useSettled } from './parts';
import { useWords } from './words';

export function Filters({ about, filter, onChange }: { about: About; filter: Filter; onChange: (filter: Filter) => void }) {
    const { t } = useWords();
    const [open, setOpen] = useState(false);
    const set = (more: Partial<Filter>) => onChange({ ...filter, ...more });
    const used = [filter.node, filter.game, filter.state, filter.label, filter.owner].filter((one) => (Array.isArray(one) ? one.length : one)).length;
    const many = (key: 'node' | 'game' | 'label', of: { id: number; name: string; servers?: number }[]) => (
        <Box id={`fleetx-${key}`} label={t(`filter.${key}`)}>
            <Select id={`fleetx-${key}`} multiple value={filter[key] ?? []} placeholder={t('any')} options={of.map((one) => ({ value: one.id, label: one.name, textLabel: one.name }))} onChange={(value) => set({ [key]: value.map(Number) })} />
        </Box>
    );
    return (
        <div className='fleetx-filters' data-open={open || undefined}>
            <Button isSecondary className='fleetx-more' aria-expanded={open} onClick={() => setOpen(!open)}>
                {used ? t('filters_used', { count: used }) : t('filters')}
            </Button>
            <div className='fleetx-boxes'>
                {many('node', about.nodes)}
                {many('game', about.games)}
                <Box id='fleetx-state' label={t('filter.state')}>
                    <Select id='fleetx-state' multiple value={filter.state ?? []} placeholder={t('any')} options={states.map((one) => ({ value: one, label: t(`state.${one}`) }))} onChange={(value) => set({ state: value as Filter['state'] })} />
                </Box>
                {many('label', [...about.labels, ...(about.labels.length ? [{ id: 0, name: t('labels.without') }] : [])])}
                <Box id='fleetx-owner' label={t('filter.owner')}>
                    <Person id='fleetx-owner' value={filter.owner} placeholder={t('any')} clear={t('any')} onChange={(owner) => set({ owner })} />
                </Box>
                <Box id='fleetx-group' label={t('filter.group')}>
                    <Select id='fleetx-group' value={filter.group ?? 'none'} options={['none', ...groups].map((one) => ({ value: one, label: t(`group.${one}`) }))} onChange={(value) => set({ group: value === 'none' ? undefined : (value as Filter['group']) })} />
                </Box>
                <Box id='fleetx-sort' label={t('filter.sort')}>
                    <div className='fleetx-sort'>
                        <Select id='fleetx-sort' value={filter.sort ?? 'name'} options={sorts.map((one) => ({ value: one, label: t(`sort.${one}`) }))} onChange={(value) => set({ sort: value as Filter['sort'], down: String(value).match(/memory|cpu|disk|created/) ? true : undefined })} />
                        <button type='button' className='fleetx-turn' aria-label={t(filter.down ? 'falling' : 'rising')} title={t(filter.down ? 'falling' : 'rising')} onClick={() => set({ down: !filter.down || undefined })}>
                            {filter.down ? <ArrowDownWideNarrow size={18} aria-hidden /> : <ArrowUpNarrowWide size={18} aria-hidden />}
                        </button>
                    </div>
                </Box>
            </div>
        </div>
    );
}

const Box = ({ id, label, children }: { id: string; label: string; children: ReactNode }) => (
    <div className='fleetx-box'>
        <label htmlFor={id}>{label}</label>
        {children}
    </div>
);

/** One person out of thousands: asked for while typing. */
export function Person({ id, value, placeholder, clear, onChange }: { id: string; value?: number; placeholder?: string; clear?: string; onChange: (id: number | undefined, name?: string) => void }) {
    const { t } = useWords();
    const [typed, setTyped] = useState('');
    const found = usePeople(useSettled(typed));
    const now = usePeople('', value);
    const people = [...(value ? (now.data ?? []).filter((one) => one.id === value) : []), ...(found.data ?? []).filter((one) => one.id !== value)];
    return (
        <Select
            id={id}
            value={value ?? (clear ? 0 : null)}
            placeholder={placeholder}
            searchPlaceholder={t('person_search')}
            emptyMessage={found.error ? why(found.error, t) : t('person_none')}
            onSearchChange={setTyped}
            options={[...(clear && !typed ? [{ value: 0, label: clear }] : []), ...people.map((one) => ({ value: one.id, label: <span className='fleetx-person'><bdi>{one.name}</bdi><bdi className='fleetx-quiet'>{one.email}</bdi></span>, textLabel: one.name }))]}
            onChange={(next) => onChange(Number(next) || undefined, people.find((one) => one.id === Number(next))?.name)}
        />
    );
}
