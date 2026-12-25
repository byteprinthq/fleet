<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

final class ListController
{
    /** Everything the page needs besides the servers, in one answer. */
    public function about(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->sees($user);
        $counts = fn (string $column) => DB::table('servers')->selectRaw("$column as id, count(*) as count")->groupBy($column)->pluck('count', 'id');
        $nodes = $counts('node_id');
        $games = $counts('egg_id');

        return new JsonResponse([
            'nodes' => DB::table('nodes')->orderBy('name')->get(['id', 'name', 'maintenance_mode'])->map(fn ($one): array => ['id' => $one->id, 'name' => $one->name, 'servers' => $nodes[$one->id] ?? 0, 'maintenance' => (bool) $one->maintenance_mode]),
            'games' => DB::table('eggs')->whereIn('id', $games->keys())->orderBy('name')->get(['id', 'name'])->map(fn ($one): array => ['id' => $one->id, 'name' => $one->name, 'servers' => $games[$one->id] ?? 0]),
            'labels' => LabelController::labels(),
            'views' => LabelController::views($user),
            'kinds' => array_values(array_filter(Kind::ALL, fn (string $kind): bool => Kind::may($user, $kind))),
            'running' => Run::query()->whereIn('status', Run::ACTIVE)->orderByDesc('id')->limit(5)->get()->map(RunController::line(...)),
            'news' => Tell::can(),
        ]);
    }

    public function servers(Request $request): JsonResponse
    {
        $this->sees($request->user());
        $asked = $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000'], 'per' => ['sometimes', 'integer', 'in:25,50,100']]);
        $filter = Filter::from($request->query());
        $rows = $filter->rows();
        $per = (int) ($asked['per'] ?? 50);
        $pages = max(1, (int) ceil(count($rows) / $per));
        $page = min((int) ($asked['page'] ?? 1), $pages);
        $here = array_slice($rows, ($page - 1) * $per, $per);
        $groups = [];
        if ($filter->grouped()) {
            $shown = array_flip(array_map(fn ($row): string => $row->grouped ?? '', $here));
            foreach ($rows as $row) {
                if (isset($shown[$key = $row->grouped ?? ''])) {
                    $groups[$key] ??= ['key' => $key, 'name' => $key === '' ? null : explode("\x1f", $key)[0], 'servers' => 0, 'memory' => 0, 'disk' => 0];
                    $groups[$key]['servers']++;
                    $groups[$key]['memory'] += $row->memory;
                    $groups[$key]['disk'] += $row->disk;
                }
            }
        }
        $ids = array_column($here, 'id');
        $full = DB::table('servers')->join('users', 'users.id', '=', 'servers.owner_id')->join('nodes', 'nodes.id', '=', 'servers.node_id')->join('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->leftJoin('allocations', 'allocations.id', '=', 'servers.allocation_id')->whereIn('servers.id', $ids)
            ->get(['servers.id', 'servers.name', 'servers.backup_limit', 'users.username', 'users.id as owner_id', 'nodes.name as node', 'eggs.name as game', 'allocations.ip', 'allocations.ip_alias', 'allocations.port'])->keyBy('id');
        $labels = DB::table('fleetx_labelled')->whereIn('server_id', $ids)->get()->groupBy('server_id');

        return new JsonResponse([
            'count' => count($rows), 'pages' => $pages, 'page' => $page,
            'memory' => array_sum(array_column($rows, 'memory')), 'disk' => array_sum(array_column($rows, 'disk')),
            'groups' => array_values($groups),
            'servers' => array_values(array_filter(array_map(function ($row) use ($full, $labels): ?array {
                // Deleted between the two questions.
                if (! $more = $full->get($row->id)) {
                    return null;
                }

                return [
                    'id' => $row->id, 'uuid' => $row->uuid, 'name' => $more->name, 'node' => $more->node, 'node_id' => $row->node_id, 'game' => $more->game, 'owner' => $more->username, 'owner_id' => $more->owner_id,
                    'status' => States::word($row->status, (bool) $row->moving, null), 'memory' => $row->memory, 'cpu' => $row->cpu, 'disk' => $row->disk, 'backups' => $more->backup_limit,
                    'address' => $more->port === null ? null : ($more->ip_alias ?: $more->ip).':'.$more->port, 'group' => $row->grouped ?? '',
                    'labels' => ($labels->get($row->id) ?? collect())->pluck('label_id')->values(),
                ];
            }, $here))),
        ]);
    }

    /** What the servers of one page do right now. Asked after the list, so that a node that is away does not hold it up. */
    public function states(Request $request): JsonResponse
    {
        $this->sees($request->user());
        $ids = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer']])['ids'];
        $servers = DB::table('servers')->whereIn('id', $ids)->get(['id', 'uuid', 'node_id', 'status']);
        $known = States::of($servers->pluck('node_id')->unique()->values()->all());
        $moving = DB::table('server_transfers')->whereIn('server_id', $ids)->whereNull('successful')->pluck('server_id')->flip();

        return new JsonResponse((object) $servers->mapWithKeys(function ($one) use ($known, $moving): array {
            $live = isset($known[$one->node_id]) ? $known[$one->node_id][$one->uuid] ?? ['offline', 0, 0, 0] : [null, null, null, null];

            return [$one->id => ['state' => States::word($one->status, $moving->has($one->id), $live[0]), 'memory' => $live[1], 'cpu' => $live[2], 'disk' => $live[3]]];
        })->all());
    }

    public function people(Request $request): JsonResponse
    {
        abort_unless(Kind::may($request->user(), 'owner'), 403);
        $asked = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'id' => ['nullable', 'integer']]);
        $like = addcslashes(trim((string) ($asked['q'] ?? '')), '\\%_');

        return new JsonResponse(DB::table('users')
            ->when($asked['id'] ?? null, fn ($query, $id) => $query->where('id', $id), fn ($query) => $query->where(fn ($query) => $query->where('username', 'like', "%$like%")->orWhere('email', 'like', "%$like%")))
            ->orderBy('username')->limit(20)->get(['id', 'username', 'email'])->map(fn ($one): array => ['id' => $one->id, 'name' => $one->username, 'email' => $one->email]));
    }

    private function sees(?User $user): void
    {
        abort_unless($user?->can('admin:servers.read') ?? false, 403);
    }
}
