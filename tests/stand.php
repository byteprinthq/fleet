<?php

// A panel with the files next to this one, two pretended nodes, and servers and people of its own. Everything is taken away at the end.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
// The files next to this one, not the ones that are installed.
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Fleet\\') && is_file($file = __DIR__.'/../php/'.str_replace('\\', '/', substr($class, 6)).'.php')) {
        require $file;
    }
}, prepend: true);
foreach (glob(__DIR__.'/../php/*.php') as $file) {
    class_exists('Fleet\\'.basename($file, '.php'));
}
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/'));
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
// The turns are taken here, one by one, not by the panel's queue.
config(['queue.default' => 'sync']);

$wrong = $asked = 0;
function is(string $what, mixed $want, mixed $got): void
{
    $GLOBALS['asked']++;
    if ($want !== $got) {
        $GLOBALS['wrong']++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', mb_strimwidth((string) json_encode($got), 0, 600), "\n";
    }
}

/** @return array{int, mixed} */
function ask(User $user, string $method, string $url, array $body = []): array
{
    global $app, $kernel;
    $app->forgetScopedInstances();
    $request = Request::create("/api/admin/extensions/fleet$url", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($user->fresh());
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
}

function done(): never
{
    echo "{$GLOBALS['asked']} asked, {$GLOBALS['wrong']} wrong\n";
    exit($GLOBALS['wrong'] === 0 ? 0 : 1);
}

final class Stand
{
    public string $mark;

    /** @var list<int> */
    public array $nodes = [];

    /** @var list<int> */
    public array $users = [];

    /** @var list<int> */
    public array $labels = [];

    /** @var list<int> */
    private array $ports = [];

    private int $next = 40000;

    /** @var resource|null */
    private $process = null;

    private $pipe = null;

    public User $a;

    public User $b;

    public User $guest;

    public function __construct(bool $wings = true)
    {
        $this->mark = 'fleettest'.Str::lower(Str::random(6));
        $first = random_int(20000, 45000);
        $this->ports = [$first, $first + 1];
        $tokens = [];
        foreach (['a', 'b'] as $n => $name) {
            [$id, $token] = [Str::random(16), Str::random(64)];
            $tokens[] = "$id.$token";
            $this->nodes[] = DB::table('nodes')->insertGetId(['uuid' => (string) Str::uuid(), 'public' => 0, 'name' => "$this->mark-$name", 'location_id' => DB::table('locations')->value('id'), 'fqdn' => '127.0.0.1', 'scheme' => 'http',
                'memory' => 16384, 'memory_overallocate' => 0, 'disk' => 100000, 'disk_overallocate' => 0, 'daemon_token_id' => $id, 'daemon_token' => encrypt($token), 'daemonListen' => $this->ports[$n], 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['a' => 1, 'b' => 1, 'guest' => 0] as $who => $root) {
            $this->users[] = $id = DB::table('users')->insertGetId(['uuid' => (string) Str::uuid(), 'username' => "$this->mark-$who", 'email' => "$this->mark-$who@example.test", 'password' => 'none', 'language' => 'en', 'root_admin' => $root, 'use_totp' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $this->$who = User::query()->findOrFail($id);
        }
        register_shutdown_function($this->clear(...));
        if ($wings) {
            $this->process = proc_open(['python3', __DIR__.'/wings.py', (string) $this->ports[0], $tokens[0], (string) $this->ports[1], $tokens[1], 'http://127.0.0.1'], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $this->pipe);
            if (trim((string) fgets($this->pipe[1])) !== 'ready') {
                exit("the pretended Wings did not start\n");
            }
        }
    }

    /** @param array<string, mixed> $more @param array<string, mixed>|null $live null: the node does not know it @return int */
    public function server(string $name, array $more = [], ?array $live = [], int $ports = 1, int $node = 0): int
    {
        $uuid = (string) Str::uuid();
        $egg = DB::table('eggs')->orderBy('id')->first();
        $allocations = array_map(fn (): int => $this->port($node), range(1, $ports));
        $id = DB::table('servers')->insertGetId([...['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'node_id' => $this->nodes[$node], 'name' => $name, 'description' => '', 'owner_id' => $this->guest->id, 'memory' => 1024, 'swap' => 0, 'disk' => 2048, 'io' => 500,
            'cpu' => 100, 'threads' => null, 'oom_disabled' => 0, 'allocation_id' => $allocations[0], 'nest_id' => $egg->nest_id, 'egg_id' => $egg->id, 'startup' => 'x', 'image' => 'x', 'allocation_limit' => 3, 'database_limit' => 2, 'backup_limit' => 1, 'created_at' => now(), 'updated_at' => now(), 'installed_at' => now()], ...$more]);
        DB::table('allocations')->whereIn('id', $allocations)->update(['server_id' => $id]);
        if ($live !== null) {
            $this->wings(['servers' => [$uuid => ['port' => $this->ports[$node], ...$live]]]);
        }

        return $id;
    }

    public function port(int $node, ?int $port = null): int
    {
        return DB::table('allocations')->insertGetId(['node_id' => $this->nodes[$node], 'ip' => '127.0.0.1', 'port' => $port ?? $this->next++, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    public function wings(array $body = []): array
    {
        return Http::post("http://127.0.0.1:{$this->ports[0]}/control", $body ?: ['set' => (object) []])->json();
    }

    /** Which nodes do not answer. */
    public function down(int ...$nodes): void
    {
        $this->wings(['set' => ['down' => array_map(fn (int $n): int => $this->ports[$n], $nodes)]]);
        $this->forget();
    }

    public function forget(): void
    {
        foreach ($this->nodes as $id) {
            Fleet\States::forget($id);
        }
    }

    public function row(int $id): ?stdClass
    {
        return DB::table('servers')->find($id);
    }

    public function live(int $id): ?array
    {
        return $this->wings()['servers'][$this->row($id)->uuid] ?? null;
    }

    /** @param list<int> $ids @return array<string, mixed> the plan as the page sees it */
    public function plan(User $user, string $kind, array $input, array $ids): array
    {
        $this->forget();
        [$code, $said] = ask($user, 'POST', '/runs', ['kind' => $kind, 'input' => $input, 'ids' => $ids]);
        if ($code !== 200 && $code !== 201) {
            return ['code' => $code, 'said' => $said];
        }

        return $this->run($said['id'], $user);
    }

    /** @return array<string, mixed> */
    public function run(int $id, ?User $user = null): array
    {
        return ask($user ?? $this->a, 'GET', "/runs/$id")[1];
    }

    /** @param array<string, mixed> $more @return array{int, mixed} */
    public function begin(int $id, ?User $user = null, array $more = []): array
    {
        return ask($user ?? $this->a, 'POST', "/runs/$id/begin", ['per_node' => 2, 'pause_on_fail' => false, 'wait' => 0, 'tell' => false, ...$more]);
    }

    /** Takes turns until the run is over, holds, or it takes too long. */
    public function work(int $id, int $most = 40, ?callable $between = null): Fleet\Run
    {
        $until = microtime(true) + $most;
        do {
            $wait = app(Fleet\Worker::class)->turn($run = Fleet\Run::query()->findOrFail($id));
            $stop = $between ? $between($run->refresh()) === false : false;
            $wait === null || $stop ?: usleep((int) (min($wait, 0.4) * 1_000_000));
        } while ($wait !== null && ! $stop && microtime(true) < $until);

        return $run->refresh();
    }

    /** @return array<int, string> server: status and reason */
    public function ends(int $run): array
    {
        return DB::table('fleetx_steps')->where('run_id', $run)->orderBy('id')->get()->mapWithKeys(fn ($one): array => [$one->server_id => trim("$one->status $one->reason")])->all();
    }

    private function clear(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($this->process) {
            fclose($this->pipe[0]);
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $servers = DB::table('servers')->whereIn('node_id', $this->nodes)->pluck('id');
        $uuids = DB::table('servers')->whereIn('id', $servers)->pluck('uuid');
        $runs = DB::table('fleetx_runs')->whereIn('user_id', $this->users)->pluck('id');
        if (class_exists(News\Models\Note::class)) {
            rescue(function (): void {
                News\Models\Note::query()->whereIn('author_id', $this->users)->get()->each->delete();
                News\Desk::changed();
            });
        }
        $logs = DB::table('activity_logs')->where(fn ($query) => $query->where('actor_type', 'user')->whereIn('actor_id', $this->users))->pluck('id')
            ->merge(DB::table('activity_log_subjects')->where('subject_type', 'server')->whereIn('subject_id', $servers)->pluck('activity_log_id'));
        DB::table('activity_logs')->whereIn('id', $logs)->delete();
        DB::table('fleetx_runs')->whereIn('id', $runs)->delete();
        DB::table('fleetx_views')->whereIn('user_id', $this->users)->delete();
        DB::table('fleetx_labels')->whereIn('id', $this->labels)->delete();
        DB::table('fleetx_labelled')->whereIn('server_id', $servers)->delete();
        DB::table('server_transfers')->whereIn('server_id', $servers)->delete();
        DB::table('allocations')->whereIn('node_id', $this->nodes)->update(['server_id' => null]);
        DB::table('servers')->whereIn('id', $servers)->delete();
        DB::table('allocations')->whereIn('node_id', $this->nodes)->delete();
        DB::table('nodes')->whereIn('id', $this->nodes)->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        $this->forget();
        foreach ($uuids as $uuid) {
            Illuminate\Support\Facades\Cache::forget("resources:$uuid");
        }
    }
}
