<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Computers page looks for the last copy and check of every destination each minute. This answers it without reading the runs. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            $table->index(['computer_id', 'kind', 'set_id', 'destination_id', 'status', 'problem', 'id'], 'runs_results_index');
        });
    }

    public function down(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            $table->dropIndex('runs_results_index');
        });
    }
};
