<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A component can be a small fraction of a unit (one roll of wire for about 15 bars: 0.066667), so the quantity
     * keeps six decimals instead of three.
     */
    public function up(): void
    {
        Schema::table('product_components', function (Blueprint $table): void {
            $table->decimal('quantity', 12, 6)->change();
        });
    }

    public function down(): void
    {
        Schema::table('product_components', function (Blueprint $table): void {
            $table->decimal('quantity', 10, 3)->change();
        });
    }
};
