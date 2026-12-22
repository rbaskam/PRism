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
            $table->timestamp('review_requests_handled_until')->nullable();
        });

        // The requests PRism already knows aren't news, so updating it doesn't start a review of every one of them. A
        // draft's request still is once the draft is ready for review.
        DB::table('pull_requests')
            ->where('is_draft', false)
            ->update(['review_requests_handled_until' => DB::raw('github_updated_at')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pull_requests', function (Blueprint $table) {
            $table->dropColumn('review_requests_handled_until');
        });
    }
};
