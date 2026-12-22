<?php

use App\Actions\LoadPullRequestFiles;
use App\Models\PullRequest;
use App\Models\PullRequestFileView;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('marks a file as viewed in the app and on GitHub', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['node_id' => 'PR_abc']);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['markFileAsViewed' => ['clientMutationId' => null]]])]);

    $response = $this->putJson(route('pull-requests.file-views.update', $pullRequest), ['path' => 'app/Foo.php', 'viewed' => true, 'file_sha' => 'blob1']);

    $response->assertOk()->assertJson(['viewed' => true, 'synced_to_github' => true]);
    expect($pullRequest->fileViews()->sole())->path->toBe('app/Foo.php')->file_sha->toBe('blob1');
    Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'markFileAsViewed')
        && $request['variables'] === ['pullRequestId' => 'PR_abc', 'path' => 'app/Foo.php']);
});

it('keeps the viewed state in the app when GitHub cannot be reached', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create();
    PullRequestFileView::create(['pull_request_id' => $pullRequest->id, 'path' => 'app/Foo.php', 'file_sha' => 'blob1', 'viewed_at' => now()]);
    Http::fake(['api.github.com/graphql' => Http::response(['message' => 'Server Error'], 500)]);

    $response = $this->putJson(route('pull-requests.file-views.update', $pullRequest), ['path' => 'app/Foo.php', 'viewed' => false]);

    $response->assertOk()->assertJson(['viewed' => false, 'synced_to_github' => false]);
    expect($pullRequest->fileViews()->count())->toBe(0);
});

it('works out which files the user has viewed, including on github.com', function () {
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['number' => 5]);
    $repository = $pullRequest->repository;
    PullRequestFileView::create(['pull_request_id' => $pullRequest->id, 'path' => 'viewed.php', 'file_sha' => 'same', 'viewed_at' => now()]);
    PullRequestFileView::create(['pull_request_id' => $pullRequest->id, 'path' => 'edited-since.php', 'file_sha' => 'old', 'viewed_at' => now()]);
    $file = fn (string $path, string $sha): array => ['filename' => $path, 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'sha' => $sha, 'patch' => '@@ -1 +1 @@'];
    Http::fake([
        "api.github.com/repos/{$repository->full_name}/pulls/5/files*" => Http::response([
            $file('viewed.php', 'same'),
            $file('edited-since.php', 'new'),
            $file('viewed-on-web.php', 'x'),
            $file('untouched.php', 'y'),
        ]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['files' => [
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
            'nodes' => [
                ['path' => 'viewed.php', 'viewerViewedState' => 'VIEWED'],
                ['path' => 'edited-since.php', 'viewerViewedState' => 'DISMISSED'],
                ['path' => 'viewed-on-web.php', 'viewerViewedState' => 'VIEWED'],
                ['path' => 'untouched.php', 'viewerViewedState' => 'UNVIEWED'],
            ],
        ]]]]]),
    ]);

    $files = collect(app(LoadPullRequestFiles::class)->handle($pullRequest))->keyBy('path');

    expect($files->map(fn (array $file): array => [$file['is_viewed'], $file['changed_since_viewed']])->all())->toBe([
        'viewed.php' => [true, false],
        'edited-since.php' => [false, true],
        'viewed-on-web.php' => [true, false],
        'untouched.php' => [false, false],
    ]);
});

/**
 * GitHub's answer to "which files has the user ticked Viewed", for one file.
 *
 * @return array<string, mixed>
 */
function githubViewedStatesResponse(string $path, string $state): array
{
    return ['data' => ['repository' => ['pullRequest' => ['files' => [
        'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        'nodes' => [['path' => $path, 'viewerViewedState' => $state]],
    ]]]]];
}

/**
 * A pull request whose diff for head commit "abc" is already saved, with app/Foo.php not yet viewed on GitHub.
 */
function pullRequestWithSavedDiff(): PullRequest
{
    $pullRequest = PullRequest::factory()->create(['head_sha' => 'abc']);
    $pullRequest->update([
        'files_head_sha' => 'abc',
        'files_snapshot' => [
            'files' => [['path' => 'app/Foo.php', 'previous_path' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'sha' => 'blob', 'patch' => '@@ -1 +1 @@']],
            'github_viewed_states' => ['app/Foo.php' => 'UNVIEWED'],
        ],
    ]);

    return $pullRequest;
}

it('reuses the saved diff until new commits are pushed', function () {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = pullRequestWithSavedDiff();
    Http::fake(['api.github.com/graphql' => Http::response(githubViewedStatesResponse('app/Foo.php', 'UNVIEWED'))]);

    $files = app(LoadPullRequestFiles::class)->handle($pullRequest);

    expect($files[0]['path'])->toBe('app/Foo.php');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/files'));
});

it('picks up files ticked Viewed on github.com since the diff was saved', function () {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = pullRequestWithSavedDiff();
    Http::fake(['api.github.com/graphql' => Http::response(githubViewedStatesResponse('app/Foo.php', 'VIEWED'))]);

    $files = app(LoadPullRequestFiles::class)->handle($pullRequest);

    expect($files[0]['is_viewed'])->toBeTrue()
        ->and($pullRequest->fresh()->files_snapshot['github_viewed_states'])->toBe(['app/Foo.php' => 'VIEWED']);
});

it('falls back to the last known viewed states when GitHub cannot be reached', function () {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = pullRequestWithSavedDiff();
    $pullRequest->update(['files_snapshot' => [...$pullRequest->files_snapshot, 'github_viewed_states' => ['app/Foo.php' => 'VIEWED']]]);
    Http::fake(['api.github.com/graphql' => Http::response(['message' => 'Server Error'], 500)]);

    $files = app(LoadPullRequestFiles::class)->handle($pullRequest);

    expect($files[0]['is_viewed'])->toBeTrue();
});

it('keeps the diff with the commit GitHub says it is of, which PRism may not have synced yet', function (array $file, string $expected) {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = PullRequest::factory()->for(trackedRepository('acme/api'))->create(['number' => 9, 'head_sha' => 'synced']);
    $changed = ['status' => 'modified', 'additions' => 1, 'deletions' => 0, 'sha' => 'b', 'patch' => '@@ -1 +1 @@'];
    Http::fake([
        'api.github.com/repos/acme/api/pulls/9/files*' => Http::response([
            [...$changed, 'filename' => 'app/Old.php', 'status' => 'removed', 'contents_url' => 'https://api.github.com/repos/acme/api/contents/app%2FOld.php?ref=before'],
            [...$changed, 'filename' => 'app/New.php', ...$file],
        ]),
        'api.github.com/graphql' => Http::response(githubViewedStatesResponse('app/New.php', 'UNVIEWED')),
    ]);

    $this->get(route('pull-requests.show', $pullRequest))
        ->assertInertia(fn (Assert $page) => $page->reloadOnly('files', fn (Assert $reload) => $reload->where('files.head_sha', $expected)));

    expect($pullRequest->fresh()->files_head_sha)->toBe($expected);
})->with([
    'pushed since the last sync' => [['contents_url' => 'https://api.github.com/repos/acme/api/contents/app%2FNew.php?ref=pushed'], 'pushed'],
    'not told' => [[], 'synced'],
]);

it('fetches the diff again once the pull request goes into another branch', function () {
    $pullRequest = pullRequestWithSavedDiff();

    $pullRequest->update(['base_ref' => $pullRequest->base_ref, 'title' => 'New title']);
    expect($pullRequest->files_head_sha)->toBe('abc');

    $pullRequest->update(['base_ref' => 'release/2.0']);
    expect($pullRequest->files_head_sha)->toBeNull();
});

it('fetches the diff again after new commits', function () {
    Http::preventStrayRequests();
    onboardedAccount();
    $pullRequest = PullRequest::factory()->create(['number' => 9, 'head_sha' => 'new']);
    $pullRequest->update(['files_head_sha' => 'old', 'files_snapshot' => ['files' => [], 'github_viewed_states' => []]]);
    Http::fake([
        "api.github.com/repos/{$pullRequest->repository->full_name}/pulls/9/files*" => Http::response([
            ['filename' => 'app/New.php', 'status' => 'added', 'additions' => 3, 'deletions' => 0, 'sha' => 'b', 'patch' => '@@ -0,0 +1,3 @@'],
        ]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['files' => [
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [],
        ]]]]]),
    ]);

    $files = app(LoadPullRequestFiles::class)->handle($pullRequest);

    expect($files[0]['path'])->toBe('app/New.php')
        ->and($pullRequest->fresh()->files_head_sha)->toBe('new');
});
