<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LoomNode's year-round free trial: a server running only on free sats takes no uploads (files,
 * links, SFTP writes). The billing app sets this through the Application API when the trial
 * server is created and clears it on the first payment. It defaults to false, so a server the
 * billing app never mentioned, and the code from before this column, behave as they always did.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Checked first, so a migration that failed halfway can be run again.
        if (!Schema::hasColumn('servers', 'free_trial')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->boolean('free_trial')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('servers', 'free_trial')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->dropColumn('free_trial');
            });
        }
    }
};
