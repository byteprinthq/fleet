<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** Labels on servers, and filters kept under a name. Neither changes anything on a server. */
final class LabelController
{
    private const int MOST = 100;

    /** @return Collection<int, array<string, mixed>> */
    public static function labels(): Collection
    {
        // Servers that are gone are not counted.
        $counts = DB::table('fleetx_labelled')->join('servers', 'servers.id', '=', 'fleetx_labelled.server_id')->selectRaw('label_id, count(*) as count')->groupBy('label_id')->pluck('count', 'label_id');

        return Label::query()->orderBy('name')->get()->map(fn (Label $one): array => ['id' => $one->id, 'name' => $one->name, 'colour' => $one->colour, 'servers' => $counts[$one->id] ?? 0]);
    }

    /** @return Collection<int, array<string, mixed>> */
    public static function views(User $user): Collection
    {
        return View::query()->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('shared', true))->orderBy('name')->orderBy('id')->get()
            ->map(fn (View $one): array => ['id' => $one->id, 'name' => $one->name, 'shared' => $one->shared, 'mine' => $one->user_id === $user->id, 'filter' => (object) $one->filter]);
    }

    public function create(Request $request): JsonResponse
    {
        $this->may($request);
        $label = $this->read($request, new Label);
        throw_if(Label::query()->count() >= self::MOST, Refused::class, 'labels_full', ['most' => self::MOST]);
        $label->save();

        return new JsonResponse(['id' => $label->id]);
    }

    public function change(Request $request, int $label): JsonResponse
    {
        $this->may($request);
        $this->read($request, Label::query()->findOrFail($label))->save();

        return new JsonResponse([]);
    }

    public function delete(Request $request, int $label): JsonResponse
    {
        $this->may($request);
        Label::query()->whereKey($label)->delete();

        return new JsonResponse([]);
    }

    /** Puts labels on servers and takes others off. */
    public function put(Request $request): JsonResponse
    {
        $this->may($request);
        $asked = $request->validate(['on' => ['present', 'array', 'max:'.self::MOST], 'on.*' => ['integer', 'exists:fleetx_labels,id'], 'off' => ['present', 'array', 'max:'.self::MOST], 'off.*' => ['integer']]);
        $ids = Filter::chosen($request);
        DB::transaction(function () use ($asked, $ids): void {
            foreach (array_chunk($ids, 1000) as $some) {
                DB::table('fleetx_labelled')->whereIn('label_id', $asked['off'])->whereIn('server_id', $some)->delete();
                $real = DB::table('servers')->whereIn('id', $some)->pluck('id')->all();
                foreach ($asked['on'] as $label) {
                    DB::table('fleetx_labelled')->insertOrIgnore(array_map(fn (int $id): array => ['label_id' => $label, 'server_id' => $id], $real));
                }
            }
            // What stood on servers that are gone.
            DB::table('fleetx_labelled')->whereNotIn('server_id', DB::table('servers')->select('id'))->delete();
        });
        Activity::event('admin:fleet.labels')->property('count', count($ids))->log();

        return new JsonResponse(['servers' => count($ids)]);
    }

    public function keep(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('admin:servers.read'), 403);
        $asked = $request->validate(['name' => ['required', 'string', 'max:60'], 'shared' => ['required', 'boolean'], 'filter' => ['present', 'array']]);
        // Only what a filter knows is kept.
        $filter = validator($asked['filter'], Filter::rules())->validate();
        $user = $request->user();
        $view = View::query()->where('user_id', $user->id)->where('name', $asked['name'])->first() ?? new View(['user_id' => $user->id, 'name' => $asked['name']]);
        throw_if(! $view->exists && View::query()->where('user_id', $user->id)->count() >= self::MOST, Refused::class, 'views_full', ['most' => self::MOST]);
        $view->fill(['shared' => $asked['shared'], 'filter' => $filter])->save();

        return new JsonResponse(['id' => $view->id]);
    }

    public function forget(Request $request, int $view): JsonResponse
    {
        abort_unless($request->user()->can('admin:servers.read'), 403);
        abort_unless(View::query()->whereKey($view)->where('user_id', $request->user()->id)->delete() > 0, 404);

        return new JsonResponse([]);
    }

    private function read(Request $request, Label $label): Label
    {
        $asked = $request->validate([
            'name' => ['required', 'string', 'max:40', 'not_regex:/[\x00-\x1f\x7f]/', Rule::unique('fleetx_labels', 'name')->ignore($label->id)],
            'colour' => ['required', Rule::in(Label::COLOURS)],
        ], ['name.unique' => (string) trans('ext-fleet::ui.no.label_there')]);

        return $label->fill($asked);
    }

    private function may(Request $request): void
    {
        abort_unless($request->user()->can(['admin:servers.read', 'admin:servers.update']), 403);
    }
}
