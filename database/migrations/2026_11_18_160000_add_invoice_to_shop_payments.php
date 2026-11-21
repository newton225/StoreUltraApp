<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The invoice (or receipt) the shop gave for a payment: a private file, added when the payment is recorded or
     * afterwards (once).
     */
    public function up(): void
    {
        Schema::table('shop_payments', function (Blueprint $table): void {
            $table->string('invoice_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_payments', function (Blueprint $table): void {
            $table->dropColumn('invoice_path');
        });
    }
};
