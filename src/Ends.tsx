import { http, PageHeading, PanelLink } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { base } from './api';
import { count } from './amounts';
import { EndDate, type Start } from './EndDate';
import { Frame, list, Pages, Pending, When } from './parts';
import { useWords } from './words';

interface End extends Start {
    server: number;
    name: string | null;
    owner: string | null;
    suspends_at: number;
    deletes_at: number | null;
    state: 'runs' | 'told' | 'grace' | 'suspended' | 'deleting' | 'lifted';
    told_at: number | null;
    held: 'no_right' | 'shop' | 'mail' | null;
    by: string;
}

const tones = { runs: 'good', told: 'good', grace: 'busy', suspended: 'bad', deleting: 'bad', lifted: 'quiet' } as const;

/** Every server that has an end date, the nearest first. */
export default function Ends() {
    const { t, locale } = useWords();
    const [page, setPage] = useState(1);
    const [changing, setChanging] = useState<End | null>(null);
    const date = (at: number) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { dateStyle: 'long' }).format(at * 1000);
    const { data, error, refetch } = useQuery({
        queryKey: ['fleet', 'ends', page],
        queryFn: async () => {
            const { data } = await http.get<{ count: number; pages: number; ends: End[] }>(`${base}/ends`, { params: { page } });
            if (!Array.isArray(data.ends)) throw new Error('odd answer');
            return data;
        },
        placeholderData: keepPreviousData,
        staleTime: 0,
    });

    return (
        <Frame title={t('ends.title')} back={{ to: list, name: t('title') }}>
            <PageHeading title={t('ends.title')} description={t('ends.about')} />
            {!data ? (
                <Pending error={error} again={() => void refetch()} />
            ) : data.ends.length === 0 ? (
                <div className='fleetx-empty'>
                    <h2>{t('ends.none')}</h2>
                    <p>{t('ends.none_about')}</p>
                </div>
            ) : (
                <>
                    <p className='fleetx-help'>{t('found', { count: count(data.count, locale) })}</p>
                    <ul className='fleetx-list'>
                        {data.ends.map((end) => (
                            <li key={end.server} className='fleetx-past'>
                                <span className='fleetx-step-name'>
                                    <PanelLink destination={{ to: '/panel/servers/$id', params: { id: String(end.server) } }} className='fleetx-name'>
                                        <bdi>{end.name}</bdi>
                                    </PanelLink>
                                    <span className='fleetx-quiet fleetx-under'>
                                        <bdi>{end.owner}</bdi>
                                    </span>
                                </span>
                                <span className='fleetx-step-state fleetx-end-state'>
                                    <span className='fleetx-dot' data-tone={end.held ? 'bad' : tones[end.state]} aria-hidden />
                                    <span className={!end.held && end.state === 'deleting' ? 'fleetx-wrong' : undefined}>
                                        {end.held ? t(`ends.held_${end.held}`) : t(`ends.state_${end.state}`, { date: date({ told: end.told_at, grace: end.suspends_at, deleting: end.deletes_at }[end.state as string] ?? end.ends_at) })}
                                    </span>
                                </span>
                                <span className='fleetx-past-counts'>
                                    <span>
                                        {t('ends.ends')} <When at={end.ends_at} />
                                    </span>
                                    <span>
                                        {t('ends.suspends')} <When at={end.suspends_at} />
                                    </span>
                                    {end.told_at !== null && end.state !== 'told' && <span>{t('ends.state_told', { date: date(end.told_at) })}</span>}
                                    {end.deletes_at !== null && (
                                        <span>
                                            {t('ends.deletes')} <When at={end.deletes_at} />
                                        </span>
                                    )}
                                </span>
                                <button type='button' className='fleetx-link' onClick={() => setChanging(end)}>
                                    {t('ends.change')}
                                </button>
                            </li>
                        ))}
                    </ul>
                    <Pages page={page} pages={data.pages} onGo={setPage} />
                </>
            )}
            {changing && <EndDate chosen={{ ids: [changing.server] }} many={1} start={changing} onClose={() => setChanging(null)} />}
        </Frame>
    );
}
