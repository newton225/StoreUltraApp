<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product made of components is never bought itself: the option "bought ready-made" is withdrawn.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'bought_whole')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('bought_whole');
            });
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('bought_whole')->default(false);
        });
    }
};
