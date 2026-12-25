// What the pages do when an answer is late, refused, broken or missing. Every request of the pages is made wrong on purpose.
// PW=... node tests/ui.mjs [part ...]     parts: about servers states history run plan chunk slow; FAULT='502' for one kind alone
// Needs a test panel with Fleet and at least one server (PANEL, AS: its address and a root administrator), and a browser
// with DevTools on DEVTOOLS (chromium --headless --remote-debugging-port=9371).
const panel = process.env.PANEL ?? 'http://127.0.0.1:58240';
const port = process.env.DEVTOOLS ?? '9371';
const parts = process.argv.slice(2).length ? process.argv.slice(2) : ['about', 'servers', 'states', 'history', 'run', 'plan', 'chunk', 'slow'];
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

const tab = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((one) => one.type === 'page');
const socket = new WebSocket(tab.webSocketDebuggerUrl);
await new Promise((done, fail) => Object.assign(socket, { onopen: done, onerror: fail }));
let n = 0;
let fault = null;
let thrown = [];
let logged = [];
const waiting = new Map();
const send = (method, params = {}) =>
    new Promise((done, fail) => {
        const id = ++n;
        const late = setTimeout(() => fail(new Error(`no answer to ${method}`)), 150_000);
        waiting.set(id, (said) => {
            clearTimeout(late);
            said.error ? fail(new Error(said.error.message)) : done(said.result);
        });
        socket.send(JSON.stringify({ id, method, params }));
    });
const bytes = (text) => Buffer.from(text).toString('base64');
socket.onmessage = ({ data }) => {
    const said = JSON.parse(data);
    if (said.id) {
        waiting.get(said.id)?.(said);
        waiting.delete(said.id);
    } else if (said.method === 'Runtime.consoleAPICalled' && said.params.type === 'error') logged.push(said.params.args.map((one) => one.description ?? one.value ?? '').join(' ').slice(0, 300));
    else if (said.method === 'Runtime.exceptionThrown') thrown.push(said.params.exceptionDetails.exception?.description ?? said.params.exceptionDetails.text);
    else if (said.method === 'Fetch.requestPaused') {
        const { requestId, request } = said.params;
        if (!fault || !fault.url.test(request.url) || (fault.method ?? 'GET') !== request.method) return void send('Fetch.continueRequest', { requestId }).catch(() => {});
        if (fault.say === 'never') return;
        if (fault.say === 'lost') return void send('Fetch.failRequest', { requestId, errorReason: 'ConnectionFailed' }).catch(() => {});
        const [code, type, body] = fault.say;
        send('Fetch.fulfillRequest', { requestId, responseCode: code, responseHeaders: [{ name: 'Content-Type', value: type }], body: bytes(body) }).catch(() => {});
    }
};
await send('Runtime.enable');
await send('Page.enable');
await send('Network.enable');
await send('Network.setCacheDisabled', { cacheDisabled: true });
await send('Emulation.setDeviceMetricsOverride', { width: 1360, height: 900, deviceScaleFactor: 1, mobile: false });

const ev = async (expression) => (await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result.value;
/** Until it is true, at most so many seconds. */
const until = async (expression, seconds = 40) => {
    for (const end = Date.now() + seconds * 1000; Date.now() < end; await sleep(400)) if (await ev(expression).catch(() => false)) return true;
    return false;
};
const click = async (selector, text) => {
    const at = await ev(`(()=>{const e=[...document.querySelectorAll(${JSON.stringify(selector)})].find(e=>new RegExp(${JSON.stringify(text)},'i').test((e.getAttribute('aria-label')||'')+' '+e.innerText)&&e.getBoundingClientRect().width);
        if(!e)return null;e.scrollIntoView({block:'center'});const r=e.getBoundingClientRect();return{x:r.x+r.width/2,y:r.y+r.height/2}})()`);
    if (!at) return false;
    for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) await send('Input.dispatchMouseEvent', { type, ...at, button: 'left', clickCount: 1 });
    return true;
};

let asked = 0;
let wrong = 0;
const is = (what, right, more = '') => {
    asked++;
    if (!right) {
        wrong++;
        console.log(`WRONG ${what} ${more}`);
    }
};

// Sign in.
await send('Page.navigate', { url: `${panel}/auth/login` });
await until("!!document.querySelector('input[type=password]') || !location.pathname.startsWith('/auth')", 60);
if ((await ev('location.pathname')).startsWith('/auth')) {
    for (const [selector, text] of [['input[name="user"], input[type="email"], input[type="text"]', process.env.AS ?? 'admin'], ['input[type="password"]', process.env.PW]]) {
        await ev(`document.querySelector(${JSON.stringify(selector)}).focus()`);
        await send('Input.insertText', { text });
    }
    for (const type of ['keyDown', 'keyUp']) await send('Input.dispatchKeyEvent', { type, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' });
    if (!(await until("!location.pathname.startsWith('/auth')", 60))) throw new Error('the sign-in did not work');
}
await send('Fetch.enable', { patterns: [{ urlPattern: '*/api/admin/extensions/fleet/*' }, { urlPattern: '*/chunk.*.js*' }] });

const api = '/api/admin/extensions/fleet';
const open = async (path) => {
    thrown = [];
    logged = [];
    await send('Page.navigate', { url: `${panel}${path}` });
};
const page = "(document.querySelector('.fleetx-page')?.innerText ?? '')";
const all = 'document.body.innerText';
const alerts = "[...document.querySelectorAll('.fleetx-page [role=alert], [data-sonner-toast]')].map(e=>e.innerText).join(' | ')";
const button = "[...document.querySelectorAll('.fleetx-page button')].some(e=>e.innerText.trim()==='Try again')";

const html = '<!doctype html><title>Bad gateway</title><h1>nginx</h1>';
const faults = [
    ['429', [429, 'application/json', '{"errors":[{"code":"ThrottleRequestsException","status":"429","detail":"Too Many Attempts."}]}'], /Too many requests/],
    ['502', [502, 'text/html', html], /error 502/],
    ['504', [504, 'text/html', html], /error 504/],
    ['a page instead of data', [200, 'text/html', html], /cannot read/],
    ['parts missing', [200, 'application/json', '{}'], /cannot read/],
    ['no connection', 'lost', /did not answer/],
].filter(([name]) => !process.env.FAULT || name === process.env.FAULT);

/** Opens the page with one of its requests made wrong: it says what is wrong, offers to try again, and works once the request does. */
async function ask(what, path, url, say, sentence, content, seconds = 75) {
    fault = { url, say };
    await open(path);
    const said = await until(`${sentence}.test(${alerts}) && ${button}`, seconds);
    const broken = ((await ev(all)).match(/.{0,60}could not display this content.{0,40}/) ?? [''])[0];
    is(`${what}: says it and offers to try again`, said && !broken, `| broken: ${broken || 'no'} | console: ${logged.slice(0, 3).join(' // ')} | alerts: ${await ev(alerts)} | page: ${(await ev(`${page} || ${all}`)).slice(0, 150).replace(/\n/g, ' ')}`);
    is(`${what}: nothing was thrown`, thrown.length === 0, thrown[0]?.slice(0, 200));
    fault = null;
    if (!said) return;
    await click('.fleetx-page button', '^ ?Try again');
    is(`${what}: works after trying again`, await until(content, 75), `| console: ${logged.slice(0, 3).join(" // ")} | page: ${(await ev(`${page} || location.pathname + " " + ${all}`)).slice(0, 250).replace(/\n/g, ' ')}`);
}

const listed = "document.querySelectorAll('.fleetx-table .fleetx-name').length > 0";
for (const [part, path, url, content] of [
    ['about', '/panel/fleet', new RegExp(`${api}/about`), listed],
    ['servers', '/panel/fleet', new RegExp(`${api}/servers`), listed],
    ['states', '/panel/fleet', new RegExp(`${api}/states`), `${listed} && !/server states could not/.test(${page})`],
    ['history', '/panel/fleet/history', new RegExp(`${api}/runs\\?`), `/History/i.test(${page}) && !!document.querySelector('.fleetx-page .fleetx-list, .fleetx-page .fleetx-empty')`],
]) {
    if (!parts.includes(part)) continue;
    // An empty object is what the panel says when it knows nothing about any of the servers, so that one is not a fault.
    for (const [name, say, sentence] of faults) if (!(part === 'states' && name === 'parts missing')) await ask(`${part}, ${name}`, path, url, say, sentence, content);
}

/** A plan of our own to look at, thrown away again at the end. */
let plan = null;
const call = (method, path, body) =>
    ev(`fetch(${JSON.stringify(api + path)}, {method:${JSON.stringify(method)}, headers:{'Content-Type':'application/json', Accept:'application/json', 'X-XSRF-TOKEN':decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/)??[])[1]??'')}, body:${body ? JSON.stringify(JSON.stringify(body)) : 'undefined'}}).then(r=>r.json())`);
if (parts.includes('run') || parts.includes('chunk')) {
    await open('/panel/fleet');
    await until(listed, 60);
    const servers = await call('GET', '/servers');
    plan = (await call('POST', '/runs', { kind: 'suspend', input: {}, ids: [servers.servers[0].id] })).id;
}
const planShown = "!!document.querySelector('.fleetx-page .fleetx-plan')";
if (parts.includes('run')) {
    for (const [name, say, sentence] of faults) await ask(`run, ${name}`, `/panel/fleet/work/${plan}`, new RegExp(`${api}/runs/${plan}`), say, sentence, planShown);
}

if (parts.includes('chunk')) {
    for (const [name, path, content] of [['Main', '/panel/fleet', listed], ['History', '/panel/fleet/history', "!!document.querySelector('.fleetx-page .fleetx-list, .fleetx-page .fleetx-empty')"], ['RunPage', `/panel/fleet/work/${plan}`, planShown]]) {
        for (const [how, say] of [['is not there', [404, 'text/html', html]], ['does not arrive', 'lost']]) await ask(`the file of ${name} ${how}`, path, new RegExp(`chunk\\.${name}\\.`), say, /did not load properly/, content);
    }
}
if (plan) await call('DELETE', `/runs/${plan}`);

if (parts.includes('plan')) {
    for (const [name, say, sentence] of faults) {
        fault = null;
        await open('/panel/fleet');
        await until(listed, 60);
        fault = { url: new RegExp(`${api}/runs$`), method: 'POST', say };
        await click('.fleetx-table [role=checkbox]', 'Choose ');
        await sleep(800);
        await click('button', '^ ?Start');
        is(`making a plan, ${name}: says it`, await until(`${sentence}.test(${alerts})`), `| alerts: ${await ev(alerts)}`);
        is(`making a plan, ${name}: stays on the list`, (await ev('location.pathname')) === '/panel/fleet' && thrown.length === 0, `${await ev('location.pathname')} ${thrown[0]?.slice(0, 150) ?? ''}`);
    }
}

// The page gives up on an answer after 20 seconds, and asks again a few times before it says so.
if (parts.includes('slow')) await ask('servers, no answer at all', '/panel/fleet', new RegExp(`${api}/servers`), 'never', /did not answer/, listed, 120);

console.log(`${asked} asked, ${wrong} wrong`);
socket.close();
process.exit(wrong ? 1 : 0);
