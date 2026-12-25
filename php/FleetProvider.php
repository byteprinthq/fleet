<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;

final class FleetProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // What the activity log says. The panel reads its own words from files, so ours are files beside them.
        $this->app->make('translation.loader')->addPath($this->extensionPath('resources', 'activity'));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when a piece of work lost its job; nothing is started on an idle panel.
            $schedule->call(Work::wake(...))->name('fleet:wake')->everyMinute()->when(Work::waits(...));
            $schedule->call(Work::tidy(...))->name('fleet:tidy')->daily();
        });
        // The servers stay as they are. Labels, views and the history go with the extension.
        Event::listen(function (ExtensionRemoved $removed): void {
            if ($removed->identifier === 'fleet') {
                foreach (['steps', 'runs', 'views', 'labelled', 'labels'] as $table) {
                    Schema::dropIfExists("fleetx_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_fleetx_tables')->delete();
            }
        });
    }
}
