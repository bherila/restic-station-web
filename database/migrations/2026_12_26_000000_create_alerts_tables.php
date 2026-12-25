<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('alert_backup_failed')->default(true);
            $table->boolean('alert_silent')->default(true);
            $table->boolean('alert_damaged')->default(true);
            $table->unsignedSmallInteger('silent_after_days')->default(3);
            // Set while emails to this person can't be sent.
            $table->dateTime('alert_email_failing_since')->nullable();
            $table->dateTime('alert_email_tried_at')->nullable();
        });

        Schema::table('computers', function (Blueprint $table) {
            // Null for the person's own number.
            $table->unsignedSmallInteger('silent_after_days')->nullable();
            // The computer is still sending its history, so its last runs here aren't its latest.
            $table->boolean('more_runs')->default(false);
        });

        // Problems that are there now. A row goes once the email about its end was sent.
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('computer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            // Both empty for a problem of the whole computer. Not null, which would be unique each time.
            $table->string('set_id', 36)->default('');
            $table->string('destination_id', 36)->default('');
            // The computer's word for the reason, such as "storage_full".
            $table->string('problem', 40)->nullable();
            // When the person was told that it started.
            $table->dateTime('mailed_at')->nullable();
            // When it ended. They don't know that yet.
            $table->dateTime('solved_at')->nullable();
            $table->timestamps();
            $table->unique(['computer_id', 'kind', 'set_id', 'destination_id']);
        });

        // One row: whether anyone is looking.
        Schema::create('alert_watch', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            // Until then, computers get time to report after a break of this server.
            $table->dateTime('silence_counts_from')->nullable();
            $table->dateTime('looked_at')->nullable();
            // The last time that nothing went wrong.
            $table->dateTime('finished_at')->nullable();
        });
        DB::table('alert_watch')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_watch');
        Schema::dropIfExists('alerts');
        Schema::table('computers', fn (Blueprint $table) => $table->dropColumn(['silent_after_days', 'more_runs']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'alert_backup_failed', 'alert_silent', 'alert_damaged', 'silent_after_days',
            'alert_email_failing_since', 'alert_email_tried_at',
        ]));
    }
};
