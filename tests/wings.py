"""A pretended Wings for tests: two nodes in one process, on 127.0.0.1 only. Servers live in memory; nothing is ever really run.
wings.py <port a> <token a> <port b> <token b> <panel address>
POST /control {"servers": {uuid: {...}}, "set": {...}} changes it, GET /control shows it."""
import json
import sys
import threading
import time
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORTS = {int(sys.argv[1]): sys.argv[2], int(sys.argv[3]): sys.argv[4]}
PANEL = sys.argv[5]
lock = threading.RLock()
servers = {}  # uuid: {port, state, since, memory, disk, stubborn, fail_move, fail_install, crash}
rules = {'down': [], 'move': 1.0, 'stop': 0.3, 'start': 0.3, 'install': 1.0, 'silent': False}
seen = {'most_moves': 0, 'moves': 0, 'order': [], 'power': [], 'commands': []}


def tell(port, path, body=None):
    request = urllib.request.Request(PANEL + path, json.dumps(body or {}).encode(), {'Authorization': 'Bearer ' + PORTS[port], 'Content-Type': 'application/json', 'Accept': 'application/json'}, method='POST')
    try:
        urllib.request.urlopen(request, timeout=20).read()
    except Exception as trouble:
        print('panel:', path, trouble, file=sys.stderr, flush=True)


def later(seconds, work):
    timer = threading.Timer(seconds, work)
    timer.daemon = True
    timer.start()


def state(uuid, value):
    with lock:
        if uuid in servers:
            servers[uuid]['state'] = value
            servers[uuid]['since'] = time.time()


def moved(uuid, source):
    target = next(port for port in PORTS if port != source)
    with lock:
        seen['moves'] -= 1
        failed = servers.get(uuid, {}).get('fail_move')
        if not failed and uuid in servers:
            servers[uuid]['port'] = target
    tell(source if failed else target, f"/api/remote/servers/{uuid}/transfer/{'failure' if failed else 'success'}")


class Node(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *_):
        pass

    def answer(self, code, body=None):
        data = b'' if body is None else json.dumps(body).encode()
        self.send_response(code)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def handle_any(self):
        port = self.server.server_port
        body = json.loads(self.rfile.read(int(self.headers.get('Content-Length') or 0)) or b'{}')
        parts = self.path.split('?')[0].strip('/').split('/')
        if parts == ['control']:
            with lock:
                for uuid, one in body.get('servers', {}).items():
                    servers.setdefault(uuid, {'port': port, 'state': 'offline', 'since': time.time(), 'memory': 0, 'disk': 1048576}).update(one)
                for uuid in body.get('forget', []):
                    servers.pop(uuid, None)
                rules.update(body.get('set', {}))
                if body.get('fresh'):
                    seen.update(most_moves=0, order=[], power=[], commands=[])
                return self.answer(200, {'servers': servers, 'seen': seen})
        if port in rules['down']:
            self.close_connection = True
            self.connection.close()
            return None
        if self.headers.get('Authorization') != 'Bearer ' + PORTS[port].split('.', 1)[1]:
            return self.answer(401, {'error': 'no'})
        with lock:
            if parts == ['api', 'servers'] and self.command == 'GET':
                return self.answer(200, [self.show(uuid, one, True) for uuid, one in servers.items() if one['port'] == port])
            if parts[:2] != ['api', 'servers'] or len(parts) < 3:
                return self.answer(200, {'version': '1.13.6', 'architecture': 'amd64', 'cpu_count': 4, 'kernel_version': '6', 'os': 'linux'})
            uuid = parts[2]
            one = servers.get(uuid)
            if one is None or one['port'] != port:
                return self.answer(404, {'error': 'The requested resource was not found on the system.'})
            what = parts[3] if len(parts) > 3 else ''
            if self.command == 'GET':
                return self.answer(200, self.show(uuid, one))
            if what == 'commands':
                seen['commands'].append([uuid, body['commands']])
                return self.answer(204)
            if what == 'power':
                action = body['action']
                seen['power'].append([uuid, action])
                if action == 'kill':
                    state(uuid, 'offline')
                elif action == 'stop':
                    state(uuid, 'stopping')
                    one.get('stubborn') or later(rules['stop'], lambda: state(uuid, 'offline'))
                else:
                    state(uuid, 'starting')
                    later(rules['start'], lambda: state(uuid, 'offline' if one.get('crash') else 'running'))
                return self.answer(202)
            if what == 'transfer':
                if one['state'] != 'offline':
                    return self.answer(409, {'error': 'server runs'})
                seen['moves'] += 1
                seen['most_moves'] = max(seen['most_moves'], seen['moves'])
                seen['order'].append(uuid)
                later(rules['move'], lambda: moved(uuid, port))
                if rules['silent']:
                    self.close_connection = True
                    self.connection.close()
                    return None
                return self.answer(202)
            if what == 'reinstall':
                state(uuid, 'offline')
                later(rules['install'], lambda: tell(port, f'/api/remote/servers/{uuid}/install', {'successful': not one.get('fail_install'), 'reinstall': True}))
                return self.answer(202)
        return self.answer(204)

    do_GET = do_POST = do_DELETE = handle_any

    def show(self, uuid, one, full=False):
        runs = one['state'] != 'offline'
        use = {'memory_bytes': one['memory'] if runs else 0, 'cpu_absolute': 12.5 if runs else 0, 'disk_bytes': one['disk'], 'uptime': int((time.time() - one['since']) * 1000) if runs else 0, 'network': {'rx_bytes': 0, 'tx_bytes': 0}, 'state': one['state']}
        said = {'state': one['state'], 'is_suspended': False, 'utilization': use}
        return {**said, 'configuration': {'uuid': uuid, 'meta': {'name': 'x'}, 'environment': {'FILLER': 'x' * 1800}}} if full else said


class Wings(ThreadingHTTPServer):
    daemon_threads = True
    request_queue_size = 64

    def handle_error(self, request, client_address):
        pass


for number in PORTS:
    threading.Thread(target=Wings(('127.0.0.1', number), Node).serve_forever, daemon=True).start()
print('ready', flush=True)
sys.stdin.read()
