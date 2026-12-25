<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

/** End dates of servers. Root administrators only, and each action asks the panel's own right again. */
final class EndController
{
    private const int PAGE = 50;

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('admin:servers.read') ?? false, 403);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']])['page'] ?? 1);
        $count = End::query()->count();
        $pages = max(1, (int) ceil($count / self::PAGE));
        $page = min($page, $pages);
        $ends = End::query()->orderBy('ends_at')->orderBy('server_id')->forPage($page, self::PAGE)->get();
        $servers = DB::table('servers')->join('users', 'users.id', '=', 'servers.owner_id')->whereIn('servers.id', $ends->pluck('server_id'))->get(['servers.id', 'servers.name', 'servers.status', 'users.username'])->keyBy('id');

        return new JsonResponse([
            'count' => $count, 'pages' => $pages, 'page' => $page,
            'ends' => $ends->map(fn (End $end): array => [
                'server' => $end->server_id, 'name' => $servers->get($end->server_id)?->name, 'owner' => $servers->get($end->server_id)?->username,
                'ends_at' => $end->ends_at, 'grace' => $end->grace, 'remind' => $end->remind, 'delete_after' => $end->delete_after, 'suspends_at' => $end->suspendsAt(), 'deletes_at' => $end->deletesAt(),
                'state' => $end->state(), 'told_at' => $end->told_at, 'held' => $end->held, 'by' => $end->set_by_name,
            ])->values(),
        ]);
    }

    public function set(Request $request): JsonResponse
    {
        $user = $this->may($request, 'suspend');
        $asked = $request->validate([
            'ends_at' => ['required', 'integer', 'between:1,4102444800'], 'grace' => ['required', 'integer', 'between:0,365'],
            'remind' => ['present', 'array', 'list', 'max:5'], 'remind.*' => ['integer', 'between:1,365', 'distinct'],
            'delete_after' => ['nullable', 'integer', 'between:1,365'], 'typed' => ['nullable', 'string', 'max:191'],
        ]);
        $remind = array_map(intval(...), $asked['remind']);
        rsort($remind);

        return new JsonResponse(Ends::set($user, $this->chosen($request), [
            'ends_at' => (int) $asked['ends_at'], 'grace' => (int) $asked['grace'], 'remind' => $remind,
            'delete_after' => isset($asked['delete_after']) ? (int) $asked['delete_after'] : null, 'typed' => $asked['typed'] ?? null,
        ]));
    }

    public function remove(Request $request): JsonResponse
    {
        return new JsonResponse(Ends::remove($this->may($request, 'unsuspend'), $this->chosen($request)));
    }

    /** @return list<int> */
    private function chosen(Request $request): array
    {
        return Filter::chosen($request);
    }

    private function may(Request $request, string $kind): User
    {
        $user = $request->user();
        abort_unless(Kind::may($user, $kind), 403);

        return $user;
    }
}
