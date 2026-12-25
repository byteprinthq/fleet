<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleetx_ends', function (Blueprint $table): void {
            // One end date for a server. No foreign key: the clock notices that a server is gone and takes its row away.
            $table->unsignedInteger('server_id')->primary();
            // All times are seconds since 1970.
            $table->unsignedBigInteger('ends_at');
            $table->unsignedSmallInteger('grace');
            // Days before the end on which the owner gets a letter.
            $table->json('remind');
            // Days after the suspension until the server is deleted. Empty: never, the usual.
            $table->unsignedSmallInteger('delete_after')->nullable();
            // Who chose this, and under whose rights it happens.
            $table->unsignedInteger('set_by');
            $table->string('set_by_name', 191);
            // waiting, suspended, lifted
            $table->string('status', 10);
            $table->string('held', 20)->nullable();
            $table->json('told')->nullable();
            $table->unsignedBigInteger('suspended_at')->nullable();
            // The clock suspended it, so a later date brings it back.
            $table->boolean('ours')->default(false);
            $table->unsignedBigInteger('next_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleetx_ends');
    }
};
