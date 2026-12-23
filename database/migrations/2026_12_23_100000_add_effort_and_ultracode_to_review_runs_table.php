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
        Schema::table('review_runs', function (Blueprint $table) {
            // Not known for reviews from before users could choose.
            $table->string('effort')->nullable();
            $table->boolean('ultracode')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            $table->dropColumn(['effort', 'ultracode']);
        });
    }
};
