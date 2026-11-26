<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recus_dettes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('vente_id')->index();
            $table->string('encaisseur_type')->nullable();
            $table->unsignedBigInteger('encaisseur_id')->nullable();
            $table->json('details');
            $table->timestamp('annule_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recus_dettes');
    }
};
