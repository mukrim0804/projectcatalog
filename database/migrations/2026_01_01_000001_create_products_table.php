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
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('sandbox_token', 64)->default('default')->index();
            $table->string('sku', 32);
            $table->string('name', 140);
            $table->string('category', 60)->default('Umum');
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('stock')->default(0);
            $table->unsignedInteger('initial_stock')->default(0);
            $table->unsignedInteger('low_stock_threshold')->default(3);
            $table->timestamps();

            $table->unique(['sandbox_token', 'sku']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
