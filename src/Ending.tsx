import { useCurrentServerRequired } from '@pterodactyl/sdk';
import { useSaid } from './plans';
import { useWords } from './words';

interface Said {
    ends_at: number;
    suspends_at: number;
    deletes_at: number | null;
}

/** Above the console of a server with an end date: how long is left. The panel says it along with the server, so nothing is asked. */
export default function Ending() {
    const { uuid } = useCurrentServerRequired().attributes;
    const said = useSaid<{ end?: Said }>('fleet', uuid);
    return said?.end ? <Banner end={said.end} /> : null;
}

function Banner({ end }: { end: Said }) {
    const { t, locale, dir, silent } = useWords();
    if (silent) return null;
    const date = (at: number) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { dateStyle: 'long' }).format(at * 1000);
    const days = Math.ceil((end.ends_at - Date.now() / 1000) / 86_400);
    return (
        <div dir={dir} role='status' className='fleetx-ending'>
            <span className='fleetx-dot' data-tone={days > 7 ? 'quiet' : 'bad'} aria-hidden />
            <p>
                <strong>{days > 0 ? t('mine.in', { count: days, date: date(end.ends_at) }) : t('mine.over', { date: date(end.suspends_at) })}</strong>
                {days > 0 && <span> {t('mine.then', { date: date(end.suspends_at) })}</span>}
                {end.deletes_at !== null && <span> {t('mine.delete', { date: date(end.deletes_at) })}</span>}
            </p>
        </div>
    );
}
