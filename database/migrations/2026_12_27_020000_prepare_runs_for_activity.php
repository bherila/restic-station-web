<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            // When it started, but never after it arrived: a run from a clock that was years ahead
            // would otherwise stay at the top of the history for years. Always set.
            $table->dateTime('listed_at')->nullable();
            // As they were called then. Needed once the set or destination is gone.
            $table->string('set_name', 200)->nullable();
            $table->string('destination_name', 200)->nullable();
            $table->index(['computer_id', 'listed_at', 'id']);
        });
        DB::table('runs')->update(['listed_at' => DB::raw('case when started_at > created_at then created_at else started_at end')]);
    }

    public function down(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            $table->dropIndex(['computer_id', 'listed_at', 'id']);
            $table->dropColumn(['listed_at', 'set_name', 'destination_name']);
        });
    }
};
