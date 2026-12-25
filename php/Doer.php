<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Contracts\Servers\UpdatesServerBuild;
use Pterodactyl\Contracts\Servers\UpdatesServerDetails;
use Pterodactyl\Contracts\Transfers\InitiatesTransfers;
use Pterodactyl\Data\ServerState;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerTransfer;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Does one thing to one server, always through the panel's own services, and looks what became of it. "Done" is only what was seen:
 * a server runs when its node says so, and has moved when the panel says so.
 */
final class Doer
{
    private const int START = 120;

    private const int STOP = 180;

    private const int KILL = 60;

    /** So long a server that was stopped for its move waits for a target that went away. */
    private const int TARGET = 240;

    private const int INSTALL = 7200;

    private const int MOVE = 86_400;

    /** A move without a word for so long is marked and no longer keeps others waiting: after a node was restarted the panel never hears of it. */
    private const int QUIET = 3600;

    public function begin(Run $run, Step $step): void
    {
        $server = Server::query()->with('node')->find($step->server_id);
        if (! $server) {
            $step->end('failed', 'gone');

            return;
        }
        if ($server->node_id !== $step->node_id) {
            $step->end('failed', 'elsewhere');

            return;
        }
        // Deleting does not need the node's word first: a server the node does not know can be deleted.
        $state = in_array($run->kind, ['owner', 'delete'], true) ? null : $this->state($server);
        if ($state === false) {
            $step->end('failed', 'not_there');

            return;
        }
        $reason = Check::state($run->kind, $server->status, $server->transfer()->exists(), $server->node->isUnderMaintenance(), $server->skip_scripts, $state?->state);
        if ($reason !== null) {
            // Somebody did it already: nothing went wrong, and it was not us.
            $step->end(in_array($reason, ['is_running', 'is_stopped', 'is_suspended', 'not_suspended'], true) ? 'left' : 'failed', $reason);

            return;
        }
        match ($run->kind) {
            'move' => $this->beginMove($run, $step, $server, $state),
            'limits' => $this->limits($step, $server),
            'owner' => $this->owner($step, $server),
            'command' => $this->command($run, $step, $server),
            'delete' => $this->delete($step, $server),
            'suspend', 'unsuspend' => $this->say($step, $server, function () use ($run, $step, $server): void {
                app(TogglesServerSuspension::class)->toggle($server, $run->kind);
                $this->note("admin:server.$run->kind", $step, $server);
                $step->end('done');
            }),
            'reinstall' => $this->say($step, $server, function () use ($step, $server): void {
                app(ReinstallsServers::class)->reinstall($server);
                $this->note('admin:server.reinstall', $step, $server);
                $this->sent($step);
            }),
            default => $this->say($step, $server, function () use ($run, $step, $server): void {
                app(SendsServerPower::class)->send($server, $run->kind);
                $this->sent($step);
            }),
        };
        States::forget($step->node_id);
    }

    /** What became of something that takes its time. */
    public function see(Run $run, Step $step): void
    {
        $server = Server::query()->with('node')->find($step->server_id);
        if (! $server) {
            $step->end('failed', 'gone');

            return;
        }
        $passed = time() - $step->sent_at;
        if ($run->kind === 'reinstall') {
            match (true) {
                $server->status === Server::STATUS_INSTALLING => $passed > self::INSTALL ? $step->end('failed', 'no_word') : null,
                in_array($server->status, [Server::STATUS_INSTALL_FAILED, Server::STATUS_REINSTALL_FAILED], true) => $step->end('failed', 'script_failed'),
                default => $step->end('done'),
            };

            return;
        }
        if ($run->kind === 'move') {
            $this->seeMove($run, $step, $server, $passed);

            return;
        }
        $state = $this->state($server);
        if ($state === false) {
            $step->end('failed', 'not_there');

            return;
        }
        match ($run->kind) {
            'start', 'restart' => $this->started($step, $state, $passed, $run->kind === 'restart', fn (string $reason) => $step->end('failed', $reason)),
            default => match (true) {
                $this->off($state) => $step->end('done'),
                $passed > ($run->kind === 'kill' ? self::KILL : self::STOP) => $step->end('failed', 'still_running'),
                default => null,
            },
        };
    }

    /** The panel's queue was killed between saying something and writing down the answer. */
    public function recover(Run $run, Step $step): void
    {
        $server = Server::query()->with('node')->find($step->server_id);
        $again = fn () => $run->status === 'stopping' ? $step->end('left', 'stopped') : $step->forceFill(['status' => 'waiting', 'phase' => null, 'begun_at' => null])->save();
        if (! $server && $run->kind === 'delete' && $step->phase !== null) {
            $step->end('done');

            return;
        }
        if (! $server || $step->phase === null) {
            $server ? $again() : $step->end('failed', 'gone');

            return;
        }
        switch ($run->kind) {
            case 'move':
                // The panel writes a transfer down before it tells the node.
                $transfer = $step->phase === 'moving' ? ServerTransfer::query()->where('server_id', $server->id)->where('new_node', $step->to_node_id)->where('new_allocation', $step->after['allocation'])->latest('id')->first() : null;
                if ($transfer && $transfer->created_at->getTimestamp() >= $step->begun_at) {
                    $step->forceFill(['transfer_id' => $transfer->id, 'sent_at' => time(), 'facts' => [...($step->facts ?? []), 'unclear' => true]])->save();

                    return;
                }
                if ($step->phase === 'starting') {
                    $step->end('done', 'moved_off');

                    return;
                }
                $again();

                return;
            case 'limits':
                if ($this->has($server, $step->after)) {
                    // Written down in the panel; the node may not have heard of it.
                    rescue(fn () => Daemon::server($server)->sync(), report: false);
                    $step->end('done');

                    return;
                }
                $again();

                return;
            case 'owner':
                $server->owner_id === $step->after['id'] ? $step->end('done') : $again();

                return;
            case 'suspend':
            case 'unsuspend':
                if ($server->isSuspended() === ($run->kind === 'suspend')) {
                    rescue(fn () => Daemon::server($server)->sync(), report: false);
                    $step->end('done');

                    return;
                }
                $again();

                return;
            case 'command':
                // Said or not, nobody knows, and a command said twice may do twice.
                $step->end('failed', 'unclear');

                return;
            case 'reinstall':
                // Never twice on a guess: a second time would run into the first.
                $server->status === Server::STATUS_INSTALLING ? $this->sent($step) : $step->end('failed', 'unclear');

                return;
            case 'restart':
                // Whether it was said shows in how long the server has been running.
                $step->forceFill(['sent_at' => $step->begun_at])->save();

                return;
            default:
                $again();
        }
    }

    /** One line to the console, with the right of whoever began the work, asked for this server. The answer of the game is not read. */
    private function command(Run $run, Step $step, Server $server): void
    {
        if (! (Auth::user()?->can('control.console', $server) ?? false)) {
            $step->end('failed', 'no_console_right');

            return;
        }
        $this->say($step, $server, function () use ($run, $step, $server): void {
            Daemon::server($server)->commands($run->input['command']);
            Activity::event('server:console.command')->subject($server)->property('command', $run->input['command'])->log();
            $step->end('done');
        });
    }

    private function delete(Step $step, Server $server): void
    {
        // The plan can be from yesterday when the work begins later.
        $reason = isset(Ends::shops([$server->id])[$server->id]) ? 'shop' : (($step->before['id'] ?? $server->owner_id) !== $server->owner_id ? 'changed' : null);
        if ($reason !== null) {
            $step->end('failed', $reason);

            return;
        }
        $this->say($step, $server, function () use ($step, $server): void {
            // Never by force: what the node could not remove is not forgotten by the panel.
            app(DeletesServers::class)->delete($server);
            $this->note('admin:server.delete', $step, $server);
            $step->end('done');
        });
    }

    private function limits(Step $step, Server $server): void
    {
        // Somebody changed it after the plan was made: the plan no longer says what would happen.
        if (! $this->has($server, $step->before)) {
            $step->end('failed', 'changed');

            return;
        }
        $this->say($step, $server, function () use ($step, $server): void {
            // What is left out is cleared by the panel, so everything is said.
            $input = [...$server->only(['memory', 'swap', 'io', 'cpu', 'threads', 'disk', 'oom_disabled', 'database_limit', 'allocation_limit', 'backup_limit'])];
            foreach ($step->after as $what => $value) {
                $input[Planner::LIMITS[$what][0]] = $value;
            }
            app(UpdatesServerBuild::class)->update($server, $input);
            $this->note('admin:server.build', $step, $server);
            // Another extension may have its own opinion about sizes.
            $this->has($server->newQuery()->findOrFail($server->id), $step->after) ? $step->end('done') : $step->end('failed', 'otherwise');
        });
    }

    private function owner(Step $step, Server $server): void
    {
        if ($server->owner_id !== $step->before['id']) {
            $step->end('failed', 'changed');

            return;
        }
        if (! User::query()->whereKey($step->after['id'])->exists()) {
            $step->end('failed', 'owner_gone');

            return;
        }
        $this->say($step, $server, function () use ($step, $server): void {
            app(UpdatesServerDetails::class)->update($server, [...$server->only(['name', 'description', 'external_id']), 'owner_id' => $step->after['id']]);
            $this->note('admin:server.details', $step, $server);
            $server->newQuery()->findOrFail($server->id)->owner_id === $step->after['id'] ? $step->end('done') : $step->end('failed', 'otherwise');
        });
    }

    private function beginMove(Run $run, Step $step, Server $server, ServerState $state): void
    {
        if ($reason = $this->hinders($run, $step, $server)) {
            $step->end('failed', ...$reason);

            return;
        }
        if ($this->off($state)) {
            $this->transfer($run, $step, $server);

            return;
        }
        // The node waits only a few seconds for a server to stop and would give up on a large one. So it is stopped first, in peace.
        $step->facts = [...($step->facts ?? []), 'ran' => $state->state !== 'stopping'];
        $this->say($step, $server, function () use ($step, $server): void {
            app(SendsServerPower::class)->send($server, 'stop');
            $this->sent($step);
        }, 'stopping');
    }

    /** What stands in the way of a move now, whatever the plan said. @return array{0: string, 1?: array<string, mixed>}|null */
    private function hinders(Run $run, Step $step, Server $server): ?array
    {
        $target = Node::query()->find($step->to_node_id);
        if (! $target) {
            return ['target_gone'];
        }
        if ($target->isUnderMaintenance()) {
            return ['target_maintenance', ['node' => $target->name]];
        }
        try {
            Daemon::node($target)->systemInformation();
        } catch (DaemonConnectionException) {
            throw new Away($target->id);
        }
        if (! $run->input['ignore_tags'] && ! $target->acceptsEgg($server->egg)) {
            return ['not_accepted', ['node' => $target->name]];
        }
        $room = Room::of([$target->id], $step)[$target->id];
        if (! $room->fits($server->memory, $server->disk)) {
            return ['no_room', ['node' => $target->name, 'memory' => $server->memory, 'disk' => $server->disk, 'free_memory' => (int) max(0, $room->mostMemory - $room->memory), 'free_disk' => (int) max(0, $room->mostDisk - $room->disk)]];
        }
        $ports = [$step->after['allocation'], ...$step->after['more']];

        return Allocation::query()->whereKey($ports)->where('node_id', $target->id)->whereNull('server_id')->count() === count($ports) ? null : ['port_taken', ['node' => $target->name]];
    }

    private function transfer(Run $run, Step $step, Server $server): void
    {
        $this->say($step, $server, function () use ($step, $server): void {
            $transfer = app(InitiatesTransfers::class)->initiate($server, Node::query()->findOrFail($step->to_node_id), $step->after['allocation'], $step->after['more']);
            $step->transfer_id = $transfer->id;
            $this->sent($step);
            Activity::event('admin:server.transfer')->subject($server)->property('name', $server->name)->property('node_id', $step->to_node_id)->property('run', $step->run_id)->log();
        }, 'moving');
        if ($step->status === 'failed') {
            $this->startAgain($step, $server);
        }
    }

    private function seeMove(Run $run, Step $step, Server $server, int $passed): void
    {
        if ($step->phase === 'moving') {
            $transfer = ServerTransfer::query()->find($step->transfer_id);
            if ($transfer?->successful === null && $transfer !== null) {
                if ($passed > (isset($step->facts['unclear']) ? 1800 : self::MOVE)) {
                    $step->end('failed', 'no_word');
                } elseif ($passed > self::QUIET && ! isset($step->facts['quiet'])) {
                    $step->forceFill(['facts' => [...($step->facts ?? []), 'quiet' => true]])->save();
                }

                return;
            }
            States::forget($step->node_id);
            States::forget($step->to_node_id);
            // The panel's word counts, and where the server stands now.
            if (! $transfer?->successful || $server->node_id !== $step->to_node_id) {
                $step->end('failed', 'move_failed');
                $this->startAgain($step, $server);

                return;
            }
            if (! ($step->facts['ran'] ?? false) || ! $run->input['start_again'] || $server->isSuspended()) {
                $step->end('done');

                return;
            }
            try {
                $step->forceFill(['phase' => 'starting', 'sent_at' => null])->save();
                app(SendsServerPower::class)->send($server, 'start');
                $this->sent($step);
            } catch (Throwable) {
                $step->end('done', 'moved_off');
            }

            return;
        }
        try {
            $state = $this->state($server);
        } catch (Away $away) {
            if ($step->phase !== 'starting') {
                if ($passed > self::STOP * 2) {
                    $step->end('failed', 'node_away');

                    return;
                }
                throw $away;
            }
            $state = null;
        }
        if ($step->phase === 'starting') {
            // It has moved in any case. Whether it runs is a second question.
            if ($state instanceof ServerState) {
                $this->started($step, $state, $passed, false, fn () => $step->end('done', 'moved_off'));
            } elseif ($passed > self::START) {
                $step->end('done', 'moved_off');
            }

            return;
        }
        if ($state === false) {
            $step->end('failed', 'not_there');

            return;
        }
        if (! $this->off($state)) {
            if ($passed > self::STOP) {
                $step->end('failed', 'still_running');
            }

            return;
        }
        // It is off. Whoever changed something in the meantime counts, and "Stop" does too.
        try {
            $reason = $run->status === 'stopping' ? ['stopped'] : $this->hinders($run, $step, $server);
        } catch (Away $away) {
            if ($passed <= self::TARGET) {
                throw $away;
            }
            // Nobody waits for ever with a server that is off.
            $reason = ['target_away', ['node' => (string) Node::query()->whereKey($away->node)->value('name')]];
        }
        if ($reason !== null) {
            $step->end($run->status === 'stopping' ? 'left' : 'failed', ...$reason);
            $this->startAgain($step, $server);

            return;
        }
        $this->transfer($run, $step, $server);
    }

    /** A server that we stopped for a move that did not happen. */
    private function startAgain(Step $step, Server $server): void
    {
        if (! ($step->facts['ran'] ?? false)) {
            return;
        }
        try {
            app(SendsServerPower::class)->send($server->refresh(), 'start');
            $step->forceFill(['facts' => [...$step->facts, 'back_on' => true]])->save();
        } catch (Throwable) {
            $step->forceFill(['facts' => [...$step->facts, 'left_off' => true]])->save();
        }
    }

    private function started(Step $step, ServerState $state, int $passed, bool $again, callable $wrong): void
    {
        // After a restart it has to have begun anew: the node counts since when it runs, in thousandths of a second.
        $anew = ! $again || $state->uptime <= ($passed + 3) * 1000;
        match (true) {
            $state->state === 'running' && $anew => $step->end('done'),
            $this->off($state) && $passed > 45 => $wrong('went_off'),
            $passed <= self::START => null,
            $anew && ! $this->off($state) => $step->end('done', 'still_starting'),
            default => $wrong('not_restarted'),
        };
    }

    private function off(ServerState $state): bool
    {
        return ! in_array($state->state, ['running', 'starting', 'stopping'], true);
    }

    /** What the node says now, not what the panel remembers. False: the node does not know this server. */
    private function state(Server $server): ServerState|false
    {
        Cache::forget("resources:$server->uuid");
        try {
            return app(ReadsServerState::class)->read($server);
        } catch (DaemonConnectionException $trouble) {
            $before = $trouble->getPrevious();
            if ($before instanceof RequestException && $before->response->status() === 404) {
                return false;
            }
            throw new Away($server->node_id);
        }
    }

    /** Says something to the panel and, through it, to the node. The step is marked first, so that a process that dies here can be understood. */
    private function say(Step $step, Server $server, callable $what, string $phase = 'saying'): void
    {
        $step->forceFill(['phase' => $phase, 'sent_at' => null])->save();
        try {
            $what();
        } catch (DaemonConnectionException $trouble) {
            $before = $trouble->getPrevious();
            if ($before instanceof RequestException && $before->response->status() < 500) {
                $step->end('failed', 'node_said', ['code' => $before->response->status()], $trouble->getMessage());

                return;
            }
            // Nobody knows whether the node heard it. What does no harm twice is said again later, the rest is not.
            if ($phase === 'moving' || in_array($step->run()->value('kind'), ['reinstall', 'restart', 'command'], true)) {
                $step->end('failed', $before instanceof ConnectionException ? 'no_answer' : 'node_said', ['code' => $before instanceof RequestException ? $before->response->status() : 0]);

                return;
            }
            throw new Away($server->node_id);
        } catch (ValidationException|DisplayException|HttpExceptionInterface $no) {
            $step->end('failed', 'refused', said: $no->getMessage());
        }
    }

    private function sent(Step $step): void
    {
        $step->forceFill(['sent_at' => time()])->save();
    }

    /** @param array<string, int> $sizes */
    private function has(Server $server, array $sizes): bool
    {
        return array_all($sizes, fn (int $value, string $what): bool => (int) $server->{Planner::LIMITS[$what][0]} === $value);
    }

    private function note(string $event, Step $step, Server $server): void
    {
        Activity::event($event)->subject($server)->property('name', $server->name)->property('run', $step->run_id)->log();
    }
}
