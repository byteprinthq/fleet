<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fleetx_ends', function (Blueprint $table): void {
            // The suspension comes later than the date says, because the letter about the end went out late.
            $table->unsignedBigInteger('suspends_at')->nullable();
            // The owner who got the letters: a new owner gets letters and time of their own.
            $table->unsignedInteger('told_to')->nullable();
            // The number of a server alone does not say that it is still the same one.
            $table->uuid('server_uuid')->nullable();
            // When the last letter went out.
            $table->unsignedBigInteger('told_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fleetx_ends', fn (Blueprint $table) => $table->dropColumn(['suspends_at', 'told_to', 'server_uuid', 'told_at']));
    }
};
