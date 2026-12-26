<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('computers', fn (Blueprint $table) => $table->boolean('partial_configuration')->default(false));
    }

    public function down(): void
    {
        Schema::table('computers', fn (Blueprint $table) => $table->dropColumn('partial_configuration'));
    }
};
