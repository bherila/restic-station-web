<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_manager')->default(false);
        });

        Schema::create('looks_after', function (Blueprint $table): void {
            $table->foreignId('carer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['carer_id', 'person_id']);
        });

        Schema::create('changes', function (Blueprint $table): void {
            $table->id();
            // Null for something that was done on the server or on the computer.
            $table->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            // Whose role or computer it is.
            $table->foreignId('person_id')->constrained('users')->cascadeOnDelete();
            // Who may look after that person from then on, or may no longer.
            $table->foreignId('carer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('what', 40);
            // The name it had then.
            $table->string('computer')->nullable();
            $table->timestamp('made_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('changes');
        Schema::dropIfExists('looks_after');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_manager');
        });
    }
};
