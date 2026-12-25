import { Button, PageContentBlock, PanelLink, Spinner, type PanelDestination } from '@pterodactyl/sdk';
import { ChevronLeft } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { why, type Label, type State, type Status } from './api';
import { useWords } from './words';

export const list: PanelDestination = { extension: 'fleet', screen: 'main' };
export const history: PanelDestination = { extension: 'fleet', screen: 'history' };
export const ends: PanelDestination = { extension: 'fleet', screen: 'ends' };
export const work = (id: number, replace = false): PanelDestination => ({ extension: 'fleet', screen: 'run', params: { run: String(id) }, replace });

/** The page around everything: its direction, and the way back above the heading. */
export function Frame({ title, back, children }: { title: string; back?: { to: PanelDestination; name: string }; children: ReactNode }) {
    const { silent, dir } = useWords();
    if (silent) {
        return (
            <PageContentBlock title=''>
                <Spinner size='large' centered />
            </PageContentBlock>
        );
    }
    return (
        <PageContentBlock title={title}>
            <div dir={dir} className='fleetx-page'>
                {back && (
                    <PanelLink destination={back.to} className='fleetx-back'>
                        <ChevronLeft size={16} aria-hidden />
                        {back.name}
                    </PanelLink>
                )}
                {children}
            </div>
        </PageContentBlock>
    );
}

export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t } = useWords();
    return error ? (
        <div className='fleetx-problem' role='alert'>
            <p>{why(error, t)}</p>
            <Button onClick={again}>{t('again')}</Button>
        </div>
    ) : (
        <div className='fleetx-loading'>
            <Spinner />
        </div>
    );
}

const tones: Record<State, string> = { running: 'good', starting: 'busy', stopping: 'busy', offline: 'quiet', unknown: 'quiet', suspended: 'bad', installing: 'busy', failed: 'bad', restoring: 'busy', moving: 'busy' };

export function Doing({ state }: { state: State }) {
    const { t } = useWords();
    return (
        <span className='fleetx-doing'>
            <span className='fleetx-dot' data-tone={tones[state]} aria-hidden />
            {t(`state.${state}`)}
        </span>
    );
}

const steps: Record<Status, string> = { blocked: 'bad', waiting: 'quiet', running: 'busy', done: 'good', failed: 'bad', left: 'quiet' };

export const Dot = ({ status }: { status: Status }) => <span className='fleetx-dot' data-tone={steps[status]} aria-hidden />;

export const Tag = ({ label }: { label: Pick<Label, 'name' | 'colour'> }) => (
    <span className='fleetx-tag' data-colour={label.colour}>
        <bdi>{label.name}</bdi>
    </span>
);

/** The heading of a dialog, in the direction of its language. */
export function Title({ children }: { children: ReactNode }) {
    const { dir } = useWords();
    return (
        <span dir={dir} className='fleetx-title'>
            {children}
        </span>
    );
}

export function Field({ id, label, help, wrong, children }: { id: string; label: ReactNode; help?: ReactNode; wrong?: string | null; children: ReactNode }) {
    return (
        <div className='fleetx-field'>
            <label htmlFor={id}>{label}</label>
            {children}
            {wrong && (
                <p role='alert' className='fleetx-wrong'>
                    {wrong}
                </p>
            )}
            {help && <p className='fleetx-help'>{help}</p>}
        </div>
    );
}

export function Pages({ page, pages, onGo }: { page: number; pages: number; onGo: (page: number) => void }) {
    const { t } = useWords();
    if (pages <= 1) return null;
    return (
        <nav className='fleetx-pages' aria-label={t('pages')}>
            <Button isSecondary disabled={page <= 1} onClick={() => onGo(page - 1)}>
                {t('previous')}
            </Button>
            <span>{t('page', { page, pages })}</span>
            <Button isSecondary disabled={page >= pages} onClick={() => onGo(page + 1)}>
                {t('next')}
            </Button>
        </nav>
    );
}

export function When({ at }: { at: number }) {
    const { locale } = useWords();
    return <time dateTime={new Date(at * 1000).toISOString()}>{new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(at * 1000)}</time>;
}

/** What is typed, a moment after the last key. */
export function useSettled<T>(value: T, wait = 250): T {
    const [settled, setSettled] = useState(value);
    useEffect(() => {
        const timer = setTimeout(() => setSettled(value), wait);
        return () => clearTimeout(timer);
    }, [value, wait]);
    return settled;
}
