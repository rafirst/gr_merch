<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_ins', function (Blueprint $table) {
            $table->foreignId('recipient_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('transfer_barangs', function (Blueprint $table) {
            $table->foreignId('to_user_id')->nullable()->after('to_cabang_id')->constrained('users')->restrictOnDelete();
        });

        Schema::table('stock_in_edit_requests', function (Blueprint $table) {
            $table->foreignId('old_recipient_user_id')->nullable()->after('new_item_id')->constrained('users')->nullOnDelete();
            $table->foreignId('new_recipient_user_id')->nullable()->after('old_recipient_user_id')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transfer_barangs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('to_user_id');
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipient_user_id');
        });

        Schema::table('stock_in_edit_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('new_recipient_user_id');
            $table->dropConstrainedForeignId('old_recipient_user_id');
        });
    }
};
