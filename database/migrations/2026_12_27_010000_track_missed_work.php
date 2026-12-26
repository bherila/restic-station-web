<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('computers', fn (Blueprint $table) => $table->longText('work')->nullable());
        Schema::table('alerts', function (Blueprint $table) {
            $table->unsignedBigInteger('success_id')->nullable();
            $table->dateTime('success_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('alerts', fn (Blueprint $table) => $table->dropColumn(['success_id', 'success_at']));
        Schema::table('computers', fn (Blueprint $table) => $table->dropColumn('work'));
    }
};
