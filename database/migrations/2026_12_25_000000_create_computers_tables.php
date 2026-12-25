<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('computers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // SHA-256 of the computer's key. Null once it is disconnected; its history stays.
            $table->char('key_hash', 64)->nullable()->unique();
            $table->string('name', 200);
            $table->string('platform', 30);
            $table->string('version', 50);
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('next_contact_by')->nullable();
            // How far the computer's clock was from ours at its last check-in.
            $table->bigInteger('clock_ahead_seconds')->nullable();
            $table->boolean('needs_attention')->default(false);
            // The backup sets as the computer last described them (docs/computer-api.yaml).
            $table->longText('sets')->nullable();
            $table->dateTime('disconnected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('connection_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('key_hash', 64)->unique();
            $table->char('code_hash', 64)->unique();
            $table->string('name', 200);
            $table->string('platform', 30);
            $table->string('version', 50);
            // Who typed the code in. Nobody can see anything until the computer agrees too.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('computer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('runs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('computer_id')->constrained()->cascadeOnDelete();
            // MariaDB would otherwise take "RunA" and "runa" for the same run.
            $table->string('run_id', 100)->collation(DB::getDriverName() === 'sqlite' ? 'binary' : 'utf8mb4_bin');
            $table->string('group_id', 100);
            $table->string('kind', 30);
            $table->uuid('set_id');
            $table->uuid('destination_id');
            $table->string('status', 30);
            $table->string('trigger', 30);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedBigInteger('files_new')->nullable();
            $table->unsignedBigInteger('files_changed')->nullable();
            $table->unsignedBigInteger('bytes_added')->nullable();
            // A category such as "storage_full", never the computer's own error text.
            $table->string('problem', 40)->nullable();
            $table->timestamps();
            $table->unique(['computer_id', 'run_id']);
            $table->index(['computer_id', 'kind', 'set_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runs');
        Schema::dropIfExists('connection_requests');
        Schema::dropIfExists('computers');
    }
};
