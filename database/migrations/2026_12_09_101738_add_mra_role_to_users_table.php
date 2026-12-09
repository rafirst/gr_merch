<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY role ENUM('admin_ho', 'admin', 'adh', 'mra', 'staff_cabang') NOT NULL DEFAULT 'staff_cabang'");
        } elseif (DB::getDriverName() === 'sqlite') {
            Schema::table('users', function (Blueprint $table) {
                $table->enum('role', ['admin_ho', 'admin', 'adh', 'mra', 'staff_cabang'])->default('staff_cabang')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('users')->where('role', 'mra')->update(['role' => 'staff_cabang']);
            DB::statement("ALTER TABLE users MODIFY role ENUM('admin_ho', 'admin', 'adh', 'staff_cabang') NOT NULL DEFAULT 'staff_cabang'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::table('users')->where('role', 'mra')->update(['role' => 'staff_cabang']);
            Schema::table('users', function (Blueprint $table) {
                $table->enum('role', ['admin_ho', 'admin', 'adh', 'staff_cabang'])->default('staff_cabang')->change();
            });
        }
    }
};
