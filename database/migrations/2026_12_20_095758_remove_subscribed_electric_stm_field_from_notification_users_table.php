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
        Schema::table('notification_users', function (Blueprint $table) {
            $table->dropColumn('subscribed_electric_stm');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('notification_users', function (Blueprint $table) {
            $table->boolean('subscribed_electric_stm')->default(false);
        });
    }
};
