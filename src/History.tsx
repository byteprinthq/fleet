import { Alert, PageHeading, PanelLink } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useHistory, why } from './api';
import { count } from './amounts';
import { Dot, Frame, list, Pages, Pending, When, work } from './parts';
import { useWords } from './words';

/** Who did what, newest first. */
export default function History() {
    const { t, locale } = useWords();
    const [page, setPage] = useState(1);
    const { data, error, refetch, isPlaceholderData } = useHistory(page);
    return (
        <Frame title={t('history')} back={{ to: list, name: t('title') }}>
            <PageHeading title={t('history')} description={t('history_about')} />
            {data && error && (
                <Alert type='warning'>
                    {t('old_list')} {why(error, t)}
                </Alert>
            )}
            {!data ? (
                <Pending error={error} again={() => void refetch()} />
            ) : data.runs.length === 0 ? (
                <div className='fleetx-empty'>
                    <h2>{t('history_none')}</h2>
                    <p>{t('history_none_about')}</p>
                </div>
            ) : (
                <ul className='fleetx-list' aria-busy={isPlaceholderData}>
                    {data.runs.map((run) => (
                        <li key={run.id} className='fleetx-past'>
                            <span className='fleetx-step-name'>
                                <PanelLink destination={work(run.id)} className='fleetx-name'>
                                    {t(run.undo ? 'undo_title' : 'run_title', { what: t(`kind.${run.kind}`) })}
                                </PanelLink>
                                <span className='fleetx-quiet fleetx-under'>
                                    <bdi>{run.by}</bdi>
                                    {run.started_at && <When at={run.started_at} />}
                                </span>
                            </span>
                            <span className='fleetx-step-state'>
                                <span className='fleetx-dot' data-tone={['running', 'stopping'].includes(run.status) ? 'busy' : run.status === 'paused' ? 'quiet' : run.counts.failed ? 'bad' : 'good'} aria-hidden />
                                {t(`run.${run.begin_at ? 'planned' : run.status === 'done' && run.counts.failed ? 'done_partly' : run.status}`)}
                            </span>
                            <span className='fleetx-past-counts'>
                                {(['done', 'failed', 'left', 'blocked'] as const).map((one) =>
                                    run.counts[one] ? (
                                        <span key={one}>
                                            <Dot status={one} />
                                            {t(`step.${one}`)} {count(run.counts[one]!, locale)}
                                        </span>
                                    ) : null,
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {data && <Pages page={page} pages={data.pages} onGo={setPage} />}
        </Frame>
    );
}
