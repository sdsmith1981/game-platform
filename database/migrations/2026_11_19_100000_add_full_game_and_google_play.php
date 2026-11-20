<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // When the player bought the full game (a product with `unlocks`): plays without limit from then on.
            $table->timestamp('full_game_at')->nullable();
        });

        Schema::table('purchases', function (Blueprint $table) {
            // Who took the payment: stripe or google_play.
            $table->string('provider')->default('stripe');
            $table->string('google_purchase_token')->nullable()->unique();
            $table->string('google_order_id')->nullable();
            $table->timestamp('refunded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropUnique(['google_purchase_token']);
            $table->dropColumn(['provider', 'google_purchase_token', 'google_order_id', 'refunded_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('full_game_at');
        });
    }
};
