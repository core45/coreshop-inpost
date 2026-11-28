<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moved from the host into core45/coreshop-inpost with its file name unchanged, so a shop
 * that already ran it (the migrations table stores the file name) skips it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paczkomat_points', function (Blueprint $table): void {
            $table->id();
            $table->string('href');
            $table->string('name')->unique()->index();
            $table->json('type')->nullable();
            $table->string('status')->index();
            $table->json('location')->nullable();
            $table->string('location_type')->nullable();
            $table->text('location_description')->nullable();
            $table->text('location_description_1')->nullable();
            $table->text('location_description_2')->nullable();
            $table->text('opening_hours')->nullable();
            $table->json('address')->nullable();
            $table->json('address_details')->nullable();
            $table->text('phone_number')->nullable();
            $table->text('payment_point_descr')->nullable();
            $table->json('functions')->nullable();
            $table->text('agency')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paczkomat_points');
    }
};
