import './styles.css';
import { definePterodactylExtension, useCurrentUser } from '@pterodactyl/sdk';
import { screen } from './Safe';

export default definePterodactylExtension({
    setup({ screens }) {
        // The API of this extension answers root administrators only, so nobody else is offered the page.
        screens.register('main', screen(() => import('./Main')), { visible: () => useCurrentUser().rootAdmin });
        screens.register('history', screen(() => import('./History')));
        screens.register('run', screen(() => import('./RunPage')));
    },
});
