<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * missing_since: when a complete sync first did not list the point. A point is deactivated only
 * when it is missing on two consecutive complete syncs, so one short or drifting API listing
 * cannot switch a live locker off. Guarded with Schema::hasColumn so a re-run is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('paczkomat_points', 'missing_since')) {
            Schema::table('paczkomat_points', function (Blueprint $table): void {
                $table->timestamp('missing_since')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('paczkomat_points', 'missing_since')) {
            Schema::table('paczkomat_points', function (Blueprint $table): void {
                $table->dropColumn('missing_since');
            });
        }
    }
};
