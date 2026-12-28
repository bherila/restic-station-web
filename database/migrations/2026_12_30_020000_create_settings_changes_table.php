<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('computers', function (Blueprint $table): void {
            // Whether it takes changes from here. Null while it never said.
            $table->boolean('remote_changes')->nullable();
        });

        // As a timestamp, MariaDB before 10.10 sets the first one to now at every change of the row, and
        // refuses an hour that the server's own time zone skips.
        Schema::table('changes', fn (Blueprint $table) => $table->dateTime('made_at')->change());
        Schema::table('invitations', fn (Blueprint $table) => $table->dateTime('expires_at')->change());

        Schema::create('settings_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('computer_id')->constrained()->cascadeOnDelete();
            $table->uuid('set_id');
            $table->foreignId('asked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('asked_at')->index();
            // The version of the settings that whoever asked had before them.
            $table->string('based_on', 64);
            $table->json('wanted');
            $table->string('status', 20);
            $table->string('reason', 30)->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->index(['computer_id', 'set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_changes');
        Schema::table('computers', function (Blueprint $table): void {
            $table->dropColumn('remote_changes');
        });
    }
};
