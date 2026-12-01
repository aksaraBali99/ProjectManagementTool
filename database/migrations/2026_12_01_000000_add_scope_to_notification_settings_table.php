<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOL-0030 phase 4: how far a personal status, priority or comment rule
 * reaches — 'mine' (tasks the user is involved in) or 'all' (every task
 * they can see, honoured only for super admins, owners and management in
 * the task's company). Existing rows become 'mine'. Team rules ignore it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_settings', function (Blueprint $table) {
            $table->string('scope')->default('mine')->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('notification_settings', function (Blueprint $table) {
            $table->dropColumn('scope');
        });
    }
};
