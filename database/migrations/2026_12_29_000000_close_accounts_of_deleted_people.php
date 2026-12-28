<?php

use BWH\Auth\Database\OAuthIdentityColumns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On MariaDB, "abc" and "ABC" were the same subject until now, and this decides whose account closes.
        OAuthIdentityColumns::ensure();
        Schema::table('users', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
