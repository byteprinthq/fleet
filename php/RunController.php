<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\User;

/** Plans, work in progress and what was done. */
final class RunController
{
    private const int PAGE = 50;

    public function plan(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(Kind::ALL)], 'input' => ['sometimes', 'array']])['kind'];
        abort_unless(Kind::may($request->user(), $kind), 403);
        $input = Planner::input($kind, $request->input('input') ?? []);

        return new JsonResponse(['id' => Planner::make($request->user(), $kind, $input, Filter::chosen($request))->id]);
    }

    public function show(Request $request, int $run): JsonResponse
    {
        $this->sees($request);
        $asked = $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000'], 'status' => ['nullable', Rule::in(['blocked', 'waiting', 'running', 'done', 'failed', 'left'])], 'q' => ['nullable', 'string', 'max:100']]);
        $run = Run::query()->findOrFail($run);
        $like = addcslashes(trim((string) ($asked['q'] ?? '')), '\\%_');
        $query = $run->steps()->when($asked['status'] ?? null, fn ($query, $status) => $query->where('status', $status))->when($like !== '', fn ($query) => $query->where('name', 'like', "%$like%"));
        $count = (clone $query)->count();
        $pages = max(1, (int) ceil($count / self::PAGE));
        $page = min((int) ($asked['page'] ?? 1), $pages);
        // A plan shows first what can be done; work shows first what is going on, then what went wrong.
        $order = $run->status === 'draft' ? "field(status, 'waiting', 'blocked')" : "field(status, 'running', 'failed', 'waiting', 'done', 'left', 'blocked')";
        $steps = $query->orderByRaw($order)->orderBy('weight')->forPage($page, self::PAGE)->get();
        $there = DB::table('servers')->whereIn('id', $steps->pluck('server_id'))->pluck('id')->flip();
        $undo = Run::query()->where('undo_of', $run->id)->where('status', '!=', 'draft')->latest('id')->first();
        $away = array_keys($run->away ?? []);

        return new JsonResponse([
            ...self::line($run),
            'input' => (object) $run->input, 'sums' => $run->sums, 'per_node' => $run->per_node, 'pause_on_fail' => $run->pause_on_fail,
            'undo_of' => $run->undo_of, 'again_of' => $run->again_of, 'undone_by' => $undo?->id,
            'old' => $run->status === 'draft' && $run->created_at->lt(now()->subSeconds(Work::OLD)),
            'may' => Kind::may($request->user(), $run->kind), 'news' => Tell::can(), 'told' => $run->news === null ? null : $run->news !== [],
            'away' => $away === [] ? [] : DB::table('nodes')->whereIn('id', $away)->pluck('name'),
            'count' => $count, 'page' => $page, 'pages' => $pages,
            'steps' => $steps->map(fn (Step $one): array => [
                'id' => $one->id, 'server' => $one->server_id, 'there' => $there->has($one->server_id), 'name' => $one->name, 'status' => $one->status, 'phase' => $one->phase, 'reason' => $one->reason,
                'facts' => (object) ($one->facts ?? []), 'before' => $one->before, 'after' => $one->after === null ? null : array_diff_key($one->after, ['allocation' => 0, 'more' => 0]), 'notes' => (object) ($one->notes ?? []), 'said' => $one->said,
                'since' => $one->begun_at, 'ended' => $one->ended_at,
            ]),
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $this->sees($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']])['page'] ?? 1);
        $query = Run::query()->where('status', '!=', 'draft');
        $count = $query->count();

        return new JsonResponse(['count' => $count, 'pages' => max(1, (int) ceil($count / 25)), 'page' => $page, 'runs' => $query->orderByDesc('id')->forPage($page, 25)->get()->map(self::line(...))]);
    }

    public function begin(Request $request, int $run): JsonResponse
    {
        $asked = $request->validate([
            'per_node' => ['required', 'integer', 'between:1,20'], 'pause_on_fail' => ['required', 'boolean'], 'wait' => ['required', 'integer', 'between:0,10080'], 'tell' => ['required', 'boolean'], 'sure' => ['nullable', 'integer:strict'],
        ]);
        Work::begin(Run::query()->findOrFail($run), $request->user(), $asked);

        return new JsonResponse([]);
    }

    public function steer(Request $request, int $run, string $what): JsonResponse
    {
        return new JsonResponse(['status' => Work::steer(Run::query()->findOrFail($run), $request->user(), $what)->status]);
    }

    /** A new plan for what did not work, or for the same servers when the old plan is too old. */
    public function again(Request $request, int $run): JsonResponse
    {
        $run = $this->mine($request, $run);
        throw_if($run->active(), Refused::class, 'still_going');
        $ids = $run->steps()->when($run->status !== 'draft', fn ($query) => $query->whereIn('status', ['failed', 'left']))->orderBy('weight')->pluck('server_id')->all();
        $undo = $run->undo_of ? Run::query()->find($run->undo_of) : null;
        throw_if($run->undo_of !== null && ! $undo, Refused::class, 'nothing');

        return new JsonResponse(['id' => Planner::make($request->user(), $run->kind, $run->input, $ids, $undo, $run)->id]);
    }

    public function undo(Request $request, int $run): JsonResponse
    {
        $run = $this->mine($request, $run);
        throw_if($run->active() || $run->status === 'draft', Refused::class, 'still_going');
        throw_unless(in_array($run->kind, Kind::BACK, true), Refused::class, 'no_way_back');

        return new JsonResponse(['id' => Planner::make($request->user(), $run->kind, $run->input, $run->steps()->where('status', 'done')->orderBy('weight')->pluck('server_id')->all(), $run)->id]);
    }

    public function drop(Request $request, int $run): JsonResponse
    {
        abort_unless($request->user()->can('admin:servers.update'), 403);
        Run::query()->whereKey($run)->where('status', 'draft')->delete();

        return new JsonResponse([]);
    }

    /** @return array<string, mixed> */
    public static function line(Run $run): array
    {
        $counts = DB::table('fleetx_steps')->where('run_id', $run->id)->selectRaw('status, count(*) as count')->groupBy('status')->pluck('count', 'status');

        return [
            'id' => $run->id, 'kind' => $run->kind, 'status' => $run->status, 'reason' => $run->reason, 'by' => $run->user_name, 'goes_by' => $run->actor_name, 'counts' => (object) $counts->all(), 'undo' => $run->undo_of !== null,
            'begin_at' => $run->begin_at !== null && $run->begin_at > time() ? $run->begin_at : null, 'made_at' => $run->created_at?->getTimestamp(), 'started_at' => $run->started_at?->getTimestamp(), 'finished_at' => $run->finished_at?->getTimestamp(), 'now' => time(),
        ];
    }

    private function mine(Request $request, int $run): Run
    {
        $run = Run::query()->findOrFail($run);
        abort_unless(Kind::may($request->user(), $run->kind), 403);

        return $run;
    }

    private function sees(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('admin:servers.read'), 403);
    }
}
