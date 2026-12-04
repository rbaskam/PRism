<?php

use App\Models\PullRequest;
use Illuminate\Support\Facades\Schema;

it('loads every column for a list except the description, conversation and diff saved from GitHub', function () {
    PullRequest::factory()->create([
        'body_html' => '<p>Adds rate limiting.</p>',
        'conversation' => ['threads' => [], 'comments' => [], 'reviews' => []],
        'files_snapshot' => ['files' => [], 'github_viewed_states' => []],
    ]);

    $pullRequest = PullRequest::query()->withoutCachedContent()->sole();

    expect(array_keys($pullRequest->getAttributes()))->toEqualCanonicalizing(
        array_values(array_diff(Schema::getColumnListing('pull_requests'), ['body_html', 'conversation', 'files_snapshot'])),
    );
});
