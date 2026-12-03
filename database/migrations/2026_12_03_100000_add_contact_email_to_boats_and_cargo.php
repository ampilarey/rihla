<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-ups, item 2 (docs/FOLLOWUPS_PLAN.md): where to e-mail somebody who
 * booked a boat or asked for cargo without a customer record, so
 * `notices:email` can reach them. Plain nullable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boat_bookings', function (Blueprint $table): void {
            $table->string('contact_email', 190)->nullable();
        });

        Schema::table('transport_requests', function (Blueprint $table): void {
            $table->string('contact_email', 190)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transport_requests', function (Blueprint $table): void {
            $table->dropColumn('contact_email');
        });

        Schema::table('boat_bookings', function (Blueprint $table): void {
            $table->dropColumn('contact_email');
        });
    }
};
