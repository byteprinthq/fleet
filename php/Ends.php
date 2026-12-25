<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/**
 * End dates: letters before, days of grace, then the suspension, and a deletion only where somebody chose it for that server and typed its
 * name. The clock looks at what is due and at what was done, never at when it ran last, so it may run late or twice. Servers that the
 * extension Shop sold have end dates of their own and are never touched.
 */
final class Ends
{
    /** So many are looked after in one turn; the rest in the next. */
    private const int BATCH = 200;

    /** Later than this, a letter counts as late and gives the time anew. */
    private const int LATE = 3600;

    /** So long a person waits for the clock when it has the same server in hand. */
    private const int PATIENCE = 10;

    /** The lifting of a suspension comes from here. */
    private static bool $own = false;

    /** @param list<int> $ids @return array<int, true> those that Shop sold and still looks after */
    public static function shops(array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('shop_orders')) {
            return [];
        }

        // The states of Shop's orders that are not over.
        return DB::table('shop_orders')->whereIn('server_id', $ids)->whereIn('status', ['present', 'making', 'active', 'suspended', 'ending'])->pluck('server_id')->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
    }

    /**
     * A new date for servers, also the way to renew one. What the clock had suspended comes back.
     *
     * @param  list<int>  $ids
     * @param  array{ends_at: int, grace: int, remind: list<int>, delete_after: int|null, typed?: string|null}  $asked
     * @return array{set: int, brought_back: int, skipped: list<array{id: int, name: string, reason: string}>} reason: shop, or failed when it could not be done for this one of many
     */
    public static function set(User $by, array $ids, array $asked): array
    {
        throw_if($asked['ends_at'] <= time(), Refused::class, 'past');
        $servers = Server::query()->whereIn('id', $ids)->get()->keyBy('id');
        throw_if($servers->isEmpty(), Refused::class, 'nobody');
        if ($asked['delete_after'] !== null) {
            // For this one server, and its name typed: nothing is ever deleted because of a choice made for many.
            throw_if(count($ids) !== 1, Refused::class, 'one_only');
            throw_unless($by->can('admin:servers.delete'), Refused::class, 'no_delete_right');
            throw_if(($asked['typed'] ?? null) !== $servers->first()->name, Refused::class, 'not_typed');
        }
        $shops = self::shops($ids);
        $set = $back = 0;
        $skipped = [];
        foreach ($servers as $server) {
            if (isset($shops[$server->id])) {
                $skipped[] = ['id' => $server->id, 'name' => $server->name, 'reason' => 'shop'];

                continue;
            }
            $one = function () use ($server, $by, $asked, &$set, &$back): void {
                // Read anew: the clock may have suspended it a moment ago.
                $server->refresh();
                $end = End::query()->find($server->id) ?? new End(['server_id' => $server->id]);
                $back += self::bringBack($end, $server, $by) ? 1 : 0;
                $end->forceFill([
                    'ends_at' => $asked['ends_at'], 'grace' => $asked['grace'], 'remind' => $asked['remind'], 'delete_after' => $asked['delete_after'], 'set_by' => $by->id, 'set_by_name' => $by->username,
                    'status' => 'waiting', 'held' => null, 'told' => null, 'suspended_at' => null, 'ours' => false, 'suspends_at' => null, 'told_to' => $server->owner_id, 'server_uuid' => $server->uuid, 'told_at' => null,
                ]);
                $end->forceFill(['next_at' => self::next($end)])->save();
                $set++;
            };
            try {
                Lock::hold("end-$server->id", $one, self::PATIENCE);
            } catch (Throwable $trouble) {
                // One that goes wrong does not keep the others from their date.
                throw_if(count($servers) === 1, $trouble);
                report($trouble);
                $skipped[] = ['id' => $server->id, 'name' => $server->name, 'reason' => 'failed'];
            }
        }
        if ($set > 0) {
            Activity::event('admin:fleet.ends')->property(['count' => $set])->log();
        }

        return ['set' => $set, 'brought_back' => $back, 'skipped' => $skipped];
    }

    /** @param list<int> $ids @return array{removed: int, brought_back: int} */
    public static function remove(User $by, array $ids): array
    {
        $removed = $back = 0;
        foreach (End::query()->whereIn('server_id', $ids)->pluck('server_id') as $id) {
            Lock::hold("end-$id", function () use ($id, $by, &$removed, &$back): void {
                if (! $end = End::query()->find($id)) {
                    return;
                }
                if ($server = Server::query()->find($id)) {
                    $back += self::bringBack($end, $server, $by) ? 1 : 0;
                }
                $end->delete();
                $removed++;
            }, self::PATIENCE);
        }
        if ($removed > 0) {
            Activity::event('admin:fleet.ends_removed')->property(['count' => $removed])->log();
        }

        return ['removed' => $removed, 'brought_back' => $back];
    }

    /** Lifts only what the clock itself had done. Whoever renews needs the panel's right for it. */
    private static function bringBack(End $end, Server $server, User $by): bool
    {
        if (! $end->exists || ! $end->ours || ! $server->isSuspended() || isset(self::shops([$server->id])[$server->id])) {
            return false;
        }
        throw_unless(Kind::may($by, 'unsuspend'), Refused::class, 'no_suspend_right');
        self::$own = true;
        try {
            app(TogglesServerSuspension::class)->toggle($server, 'unsuspend');
        } finally {
            self::$own = false;
        }
        Activity::event('admin:server.unsuspend')->subject($server)->property('name', $server->name)->log();

        return true;
    }

    /** Somebody else lifted the suspension: they decided. If they suspend it again later, that is theirs too, so nothing is deleted and renewing does not lift it. */
    public static function lifted(string $uuid): void
    {
        if (! self::$own) {
            End::query()->where('server_uuid', $uuid)->where('status', 'suspended')->update(['status' => 'lifted', 'ours' => false, 'delete_after' => null, 'next_at' => null, 'held' => null]);
        }
    }

    /** The letter that says when the server is deleted could not be sent, so it is not deleted until somebody sets the date again. */
    public static function unsent(int $id): void
    {
        End::query()->where('server_id', $id)->where('status', 'suspended')->whereNotNull('delete_after')->update(['held' => 'mail', 'next_at' => null]);
    }

    /** When the clock has to look at it again; null: never by itself. */
    public static function next(End $end): ?int
    {
        if ($end->status === 'waiting') {
            $letters = array_filter(
                array_map(fn (int $days): int => $end->ends_at - $days * End::DAY, array_filter($end->remind, fn (int $days): bool => ! in_array("soon:$days", $end->told ?? [], true))),
                fn (int $at): bool => $at < $end->ends_at,
            );
            if (! in_array('ended', $end->told ?? [], true)) {
                $letters[] = $end->ends_at;
            }
            $letters[] = $end->suspendsAt();

            return min($letters);
        }

        return $end->status === 'suspended' ? $end->deletesAt() : null;
    }

    /** One query, asked by the scheduler before anything else happens. */
    public static function due(): bool
    {
        try {
            return End::query()->where('next_at', '<=', time())->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, int> what was done */
    public static function run(int $seconds = 40): array
    {
        $done = ['told' => 0, 'suspended' => 0, 'deleted' => 0, 'held' => 0];
        $until = microtime(true) + $seconds;
        foreach (End::query()->where('next_at', '<=', time())->orderBy('next_at')->limit(self::BATCH)->pluck('server_id') as $id) {
            if (microtime(true) > $until) {
                break;
            }
            try {
                Lock::hold("end-$id", function () use ($id, &$done): void {
                    if ($end = End::query()->find($id)) {
                        $what = self::one($end);
                        $what === null || $done[$what]++;
                    }
                });
            } catch (Refused) {
                // Somebody has it in hand right now. The next turn looks again.
            } catch (Throwable $trouble) {
                report($trouble);
                // Not the first in the row for ever.
                End::query()->where('server_id', $id)->update(['next_at' => time() + 3600]);
            }
        }

        return $done;
    }

    private static function one(End $end): ?string
    {
        $now = time();
        $server = Server::query()->with('user')->find($end->server_id);
        if (! $server || ($end->server_uuid !== null && $end->server_uuid !== $server->uuid)) {
            $end->delete();

            return null;
        }
        if (isset(self::shops([$server->id])[$server->id])) {
            // Sold by Shop since: its end date counts, not ours. This one never wakes up by itself, also when Shop is removed one day.
            $end->forceFill(['held' => 'shop', 'next_at' => null])->save();

            return 'held';
        }
        if ($end->told_to !== null && $end->told_to !== $server->owner_id && in_array($end->status, ['waiting', 'suspended'], true) && ($told = self::anew($end, $server, $now)) !== null) {
            return $told;
        }
        if ($end->status === 'suspended') {
            return self::after($end, $server, $now);
        }
        if ($end->status !== 'waiting') {
            $end->forceFill(['next_at' => null])->save();

            return null;
        }
        $told = $end->told ?? [];
        // Nobody is suspended without the letters that were promised, however long the clock stood still.
        if ($now >= $end->suspendsAt() && ($told !== [] || ($end->grace === 0 && $end->remind === [])) && ($end->grace === 0 || in_array('ended', $told, true))) {
            return self::suspend($end, $server, $now);
        }
        $what = null;
        if ($now >= $end->ends_at) {
            if (! in_array('ended', $told, true)) {
                if ($now - $end->ends_at > self::LATE) {
                    $end->suspends_at = $now + self::time($end) * End::DAY;
                }
                Notice::send($server, 'ended', $end);
                $end->told_at = $now;
                $told[] = 'ended';
                $what = 'told';
            }
        } else {
            // After a standstill one letter goes out for the nearest day, not one for every day that was missed.
            $due = array_filter($end->remind, fn (int $days): bool => $now >= $end->ends_at - $days * End::DAY && ! in_array("soon:$days", $told, true));
            if ($due !== []) {
                Notice::send($server, 'soon', $end);
                $end->told_at = $now;
                array_push($told, ...array_map(fn (int $days): string => "soon:$days", $due));
                $what = 'told';
            }
        }
        $end->forceFill(['told' => array_values(array_unique($told)), 'held' => null]);
        $end->forceFill(['next_at' => self::next($end)])->save();

        return $what;
    }

    /** The days between a late letter and the suspension: the grace, or without one the shortest warning that was chosen. */
    private static function time(End $end): int
    {
        return $end->grace ?: ($end->remind === [] ? 1 : min($end->remind));
    }

    /** The server has another owner, who never got a letter: letters and time begin anew for them. */
    private static function anew(End $end, Server $server, int $now): ?string
    {
        $end->forceFill(['told_to' => $server->owner_id, 'told' => null, 'suspends_at' => null, 'told_at' => null]);
        if ($end->status !== 'suspended' || $end->delete_after === null || ! $server->isSuspended()) {
            return null;
        }
        $end->forceFill(['suspended_at' => $now, 'held' => null, 'told_at' => $now]);
        $end->forceFill(['next_at' => self::next($end)])->save();
        Notice::send($server, 'suspended', $end);

        return 'told';
    }

    private static function suspend(End $end, Server $server, int $now): ?string
    {
        // The panel's right is asked again now, however long ago the date was set.
        if (! Kind::may(User::query()->find($end->set_by), 'suspend')) {
            $end->forceFill(['held' => 'no_right', 'next_at' => $now + 3600])->save();

            return 'held';
        }
        if (in_array($server->status, ['installing', 'restoring_backup'], true) || $server->transfer()->exists()) {
            $end->forceFill(['next_at' => $now + 600])->save();

            return null;
        }
        $already = $server->isSuspended();
        if (! $already) {
            app(TogglesServerSuspension::class)->toggle($server, 'suspend');
            Activity::event('admin:server.suspend')->subject($server)->property('name', $server->name)->log();
        }
        // The days until a deletion count from now, however late the clock is: there is always time between this letter and the end.
        $end->forceFill(['status' => 'suspended', 'suspended_at' => $now, 'told_at' => $now, 'ours' => ! $already, 'held' => null]);
        $end->forceFill(['next_at' => self::next($end)])->save();
        Notice::send($server, 'suspended', $end);

        return 'suspended';
    }

    private static function after(End $end, Server $server, int $now): ?string
    {
        if (! $server->isSuspended()) {
            // Somebody lifted it by hand: they decided, and nothing is deleted or suspended again.
            $end->forceFill(['status' => 'lifted', 'ours' => false, 'delete_after' => null, 'next_at' => null])->save();

            return null;
        }
        if ($end->deletesAt() === null || $now < $end->deletesAt()) {
            $end->forceFill(['next_at' => self::next($end)])->save();

            return null;
        }
        if (! Kind::may(User::query()->find($end->set_by), 'delete')) {
            $end->forceFill(['held' => 'no_right', 'next_at' => $now + 3600])->save();

            return 'held';
        }
        if ($server->transfer()->exists()) {
            $end->forceFill(['next_at' => $now + 600])->save();

            return null;
        }
        $name = $server->name;
        // Never by force: a node that does not answer is tried again, so that no files are left behind unseen.
        app(DeletesServers::class)->delete($server);
        Activity::event('admin:fleet.ended_delete')->property(['name' => $name])->log();
        Notice::send($server, 'deleted', $end);
        $end->delete();

        return 'deleted';
    }

    /** @return array<string, mixed>|null what a person of the server is told, for the panel's own answer about it */
    public static function said(Server $server): ?array
    {
        $end = End::query()->find($server->id);
        if (! $end || $end->held === 'shop' || $end->status === 'lifted') {
            return null;
        }

        return ['ends_at' => $end->ends_at, 'suspends_at' => $end->suspendsAt(), 'deletes_at' => $end->deletesAt()];
    }
}
