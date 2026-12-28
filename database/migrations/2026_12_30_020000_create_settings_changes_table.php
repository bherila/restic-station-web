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

        Schema::create('settings_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('computer_id')->constrained()->cascadeOnDelete();
            $table->uuid('set_id');
            $table->foreignId('asked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('asked_at')->index();
            // The version of the settings that whoever asked had before them.
            $table->string('based_on', 64);
            $table->json('wanted');
            $table->string('status', 20);
            $table->string('reason', 30)->nullable();
            $table->timestamp('answered_at')->nullable();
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
