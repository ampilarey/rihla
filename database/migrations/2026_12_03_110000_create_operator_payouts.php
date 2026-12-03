<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfers Rihla made to a boat operator against a monthly statement
 * (docs/FOLLOWUPS_PLAN.md, item 4), as `payouts` are to hosts. An amount, a
 * date and the bank's reference; nobody is named. Plain indexed pointers,
 * as everywhere in Transport.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_payouts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('operator_statement_id')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('paid_on');
            $table->string('reference', 100);
            $table->unsignedBigInteger('recorded_by')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_payouts');
    }
};
