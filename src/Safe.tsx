import { Button, queryClient, type ScreenComponentProps } from '@pterodactyl/sdk';
import { Component, type ComponentType, type ReactNode } from 'react';
import { useWords } from './words';

function Broken({ again }: { again: () => void }) {
    const { silent, dir, t } = useWords();
    // Without its words the page can only speak English.
    return (
        <div dir={dir} className='fleetx-page'>
            <div className='fleetx-problem' role='alert'>
                <p>{silent ? 'This page did not load.' : t('error.page')}</p>
                <Button onClick={again}>{silent ? 'Try again' : t('again')}</Button>
            </div>
        </div>
    );
}

/** Whatever goes wrong while the page is drawn: it says so itself and can be tried again, without the panel having to step in. */
class Safe extends Component<{ children: ReactNode }, { broken: boolean }> {
    state = { broken: false };

    static getDerivedStateFromError() {
        return { broken: true };
    }

    render() {
        if (!this.state.broken) return this.props.children;
        return (
            <Broken
                again={() => {
                    queryClient.removeQueries({ queryKey: ['fleet'] });
                    this.setState({ broken: false });
                }}
            />
        );
    }
}

/**
 * A screen of this extension. Its file may not arrive, for one because the extension was updated while the page was open:
 * a browser keeps a failed file in mind, so only loading the whole page again tries it anew.
 */
export const screen = (load: () => Promise<{ default: ComponentType<ScreenComponentProps> }>) => () =>
    load().then(
        ({ default: Page }) => ({
            default: (props: ScreenComponentProps) => (
                <Safe>
                    <Page {...props} />
                </Safe>
            ),
        }),
        () => ({ default: () => <Broken again={() => window.location.reload()} /> }),
    );
