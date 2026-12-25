import './styles.css';
import { definePterodactylExtension, useCurrentUser } from '@pterodactyl/sdk';
import Ending from './Ending';
import { screen } from './Safe';

export default definePterodactylExtension({
    setup({ screens, slots }) {
        // For the people of a server that has an end date: how long is left.
        slots.register('server.console.before', Ending);
        screens.register('ends', screen(() => import('./Ends')));
        // The API of this extension answers root administrators only, so nobody else is offered the page.
        screens.register('main', screen(() => import('./Main')), { visible: () => useCurrentUser().rootAdmin });
        screens.register('history', screen(() => import('./History')));
        screens.register('run', screen(() => import('./RunPage')));
    },
});
