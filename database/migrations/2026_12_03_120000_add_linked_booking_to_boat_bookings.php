<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A return trip is two ordinary bookings made together (follow-ups plan,
 * item 6); each points at the other. A plain indexed column — no foreign
 * key — so adding it cannot make SQLite rebuild `boat_bookings` and
 * cascade-delete its tickets (AGENTS.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boat_bookings', function (Blueprint $table): void {
            $table->unsignedBigInteger('linked_booking_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('boat_bookings', function (Blueprint $table): void {
            $table->dropIndex(['linked_booking_id']);
        });

        Schema::table('boat_bookings', function (Blueprint $table): void {
            $table->dropColumn('linked_booking_id');
        });
    }
};
