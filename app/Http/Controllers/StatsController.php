<?php

namespace App\Http\Controllers;

use App\Services\ClaudeUsage;
use App\Services\ReviewerActivity;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stats: the user's review requests and reviews over time, and what Claude's work took and cost.
 */
class StatsController extends Controller
{
    public function index(Request $request, ReviewerActivity $reviewing, ClaudeUsage $claude): Response
    {
        $days = $request->integer('days');
        $days = in_array($days, ClaudeUsage::PERIODS, true) ? $days : ClaudeUsage::DEFAULT_PERIOD;

        return Inertia::render('stats/Index', [
            'days' => $days,
            'periods' => ClaudeUsage::PERIODS,
            // The start of the period, so the page draws exactly the days these numbers cover.
            'since' => now()->subDays($days)->toIso8601String(),
            'reviewing' => $reviewing->summary($days),
            'claude' => $claude->summary($days),
        ]);
    }
}
