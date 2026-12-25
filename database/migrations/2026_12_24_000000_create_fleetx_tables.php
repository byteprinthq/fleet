<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleetx_labels', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40)->unique();
            $table->string('colour', 12);
            $table->timestamps();
        });
        Schema::create('fleetx_labelled', function (Blueprint $table): void {
            $table->foreignId('label_id')->constrained('fleetx_labels')->cascadeOnDelete();
            $table->unsignedInteger('server_id')->index();
            $table->primary(['label_id', 'server_id']);
        });
        Schema::create('fleetx_views', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->string('name', 60);
            $table->boolean('shared')->default(false);
            $table->json('filter');
            $table->timestamps();
        });
        Schema::create('fleetx_runs', function (Blueprint $table): void {
            $table->id();
            // Who made it, and under whose rights it goes on. The names stay when the people are gone.
            $table->unsignedInteger('user_id');
            $table->string('user_name', 191);
            $table->unsignedInteger('actor_id');
            $table->string('actor_name', 191);
            $table->string('kind', 12);
            $table->json('input');
            $table->json('sums');
            // draft, running, paused, stopping, stopped, done
            $table->string('status', 10)->default('draft')->index();
            $table->string('reason', 30)->nullable();
            $table->unsignedTinyInteger('per_node')->default(1);
            $table->boolean('pause_on_fail')->default(false);
            $table->json('news')->nullable();
            $table->unsignedBigInteger('undo_of')->nullable()->index();
            $table->unsignedBigInteger('again_of')->nullable();
            // Nodes that did not answer: {node: {since, next}}, in seconds since 1970.
            $table->json('away')->nullable();
            // Seconds since 1970, so that no change of the clock disturbs them. Empty: nothing is waited for.
            $table->unsignedBigInteger('begin_at')->nullable();
            $table->unsignedBigInteger('next_at')->nullable()->index();
            // Which chain of jobs works on it. An older one ends by itself.
            $table->unsignedInteger('turn')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::create('fleetx_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('fleetx_runs')->cascadeOnDelete();
            // No foreign key: a server that is deleted in the middle stays in the history.
            $table->unsignedInteger('server_id')->index();
            $table->string('uuid', 36);
            $table->string('name', 191);
            $table->unsignedInteger('node_id');
            $table->unsignedInteger('to_node_id')->nullable()->index();
            $table->unsignedBigInteger('weight')->default(0);
            // blocked, waiting, running, done, failed, left
            $table->string('status', 8);
            $table->string('phase', 10)->nullable();
            $table->string('reason', 30)->nullable();
            $table->json('facts')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('notes')->nullable();
            $table->string('said', 300)->nullable();
            $table->unsignedInteger('actor_id')->nullable();
            $table->unsignedInteger('transfer_id')->nullable();
            $table->unsignedBigInteger('begun_at')->nullable();
            $table->unsignedBigInteger('sent_at')->nullable();
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->index(['run_id', 'status', 'weight']);
            $table->index(['server_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['steps', 'runs', 'views', 'labelled', 'labels'] as $table) {
            Schema::dropIfExists("fleetx_$table");
        }
    }
};
