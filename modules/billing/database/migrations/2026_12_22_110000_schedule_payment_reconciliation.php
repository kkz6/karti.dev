<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'billing_online_checkouts' => 'state',
        'billing_provider_events'  => 'state',
        'consultation_bookings'    => 'status',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $state) {
            Schema::table($table, function (Blueprint $schema) use ($state): void {
                $schema->dateTime('next_check_at')->nullable();
                $schema->index([$state, 'next_check_at', 'id']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $state) {
            Schema::table($table, function (Blueprint $schema) use ($state): void {
                $schema->dropIndex([$state, 'next_check_at', 'id']);
                $schema->dropColumn('next_check_at');
            });
        }
    }
};
