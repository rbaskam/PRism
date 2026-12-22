<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pull_requests', function (Blueprint $table) {
            $table->boolean('is_review_request_handled')->default(false);
        });

        // The requests that are open now aren't news, so updating PRism doesn't start a review of every one of them.
        DB::table('pull_requests')
            ->where('is_review_requested_from_me', true)
            ->where('is_draft', false)
            ->update(['is_review_request_handled' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pull_requests', function (Blueprint $table) {
            $table->dropColumn('is_review_request_handled');
        });
    }
};
