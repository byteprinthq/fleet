<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class FleetProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // What the activity log says. The panel reads its own words from files, so ours are files beside them.
        $this->app->make('translation.loader')->addPath($this->extensionPath('resources', 'activity'));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // What a person of a server is told about its end date goes along with the panel's own answer, so it costs no request.
        Along::with($this->id(), fn (User $user, Server $server): ?array => ($said = Ends::said($server)) === null ? null : ['end' => $said]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // One query when no end date is due.
            $schedule->call(Ends::run(...))->name('fleet:ends')->everyFiveMinutes()->withoutOverlapping(10)->when(Ends::due(...));
            // Only when a piece of work lost its job; nothing is started on an idle panel.
            $schedule->call(Work::wake(...))->name('fleet:wake')->everyMinute()->when(Work::waits(...));
            $schedule->call(Work::tidy(...))->name('fleet:tidy')->daily();
        });
        // Somebody lifts a suspension by hand. By the panel's own word, and where a new installation takes its place.
        Event::listen(static function (OperationCompleted $done): void {
            $done->operation !== 'unsuspend' || rescue(static fn () => Ends::lifted($done->serverUuid));
        });
        Server::updated(static function (Server $server): void {
            if ($server->wasChanged('status') && ($server->getPrevious()['status'] ?? null) === Server::STATUS_SUSPENDED && $server->status !== null) {
                rescue(static fn () => Ends::lifted($server->uuid));
            }
        });
        // The servers stay as they are. Labels, views and the history go with the extension.
        Event::listen(function (ExtensionRemoved $removed): void {
            if ($removed->identifier === 'fleet') {
                foreach (['ends', 'steps', 'runs', 'views', 'labelled', 'labels'] as $table) {
                    Schema::dropIfExists("fleetx_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_fleetx_tables')->orWhere('migration', 'like', '%_create_fleetx_ends_table')->orWhere('migration', 'like', '%_fleetx_ends_give_time')->delete();
            }
        });
    }
}
