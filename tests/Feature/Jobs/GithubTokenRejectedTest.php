<?php

use App\Jobs\PollNotifications;
use App\Jobs\SyncGithub;
use App\Models\GithubAccount;
use Illuminate\Support\Facades\Http;

it('asks the user to reconnect once GitHub refuses the token', function (string $job) {
    onboardedAccount();
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401)]);

    $job::dispatchSync();

    $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('github.needs_reconnect', true));
})->with([SyncGithub::class, PollNotifications::class]);

it('stops asking once GitHub accepts the token again', function (string $job) {
    $account = onboardedAccount(['token_rejected_at' => now()]);
    Http::fake([
        'api.github.com/search/issues*' => Http::response(['items' => []]),
        'api.github.com/*' => Http::response([]),
    ]);

    $job::dispatchSync();

    expect($account->fresh()->token_rejected_at)->toBeNull();
})->with([SyncGithub::class, PollNotifications::class]);

it('does not hold a refused token against the one that replaced it', function () {
    $loadedBefore = onboardedAccount(['token' => 'ghp_old']);
    GithubAccount::findOrFail($loadedBefore->id)->update(['token' => 'ghp_new']);

    $loadedBefore->markTokenRejected();

    expect($loadedBefore->fresh()->token_rejected_at)->toBeNull();
});
