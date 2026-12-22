<?php

namespace Tests\Browser\Support;

use App\Services\Github\GithubClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A stand-in for the GitHub API that browser tests talk to instead of the real thing. Describe the pull requests,
 * teams and notifications GitHub should report, call fake(), then sync so the app stores them like it would in real use.
 *
 * Unknown requests are refused, so a page that calls GitHub in a way the fake doesn't know fails its test.
 */
final class FakeGithub
{
    /**
     * The GitHub user id of the account the fake signs in as.
     */
    public const USER_ID = 583231;

    /**
     * Pull request nodes per "owner/name", shaped like GitHub's GraphQL API.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $pullRequests = [];

    /**
     * @var list<array{organization: string, slug: string, name: string}>
     */
    private array $teams = [];

    /**
     * Repositories outside the tracked ones that have a review request for the user.
     *
     * @var list<string>
     */
    private array $reviewRequestsElsewhere = [];

    /**
     * URLs of open pull requests that mention the user, for GitHub's search.
     *
     * @var list<string>
     */
    private array $mentionedIn = [];

    /**
     * URLs of open pull requests the user commented on, for GitHub's search.
     *
     * @var list<string>
     */
    private array $commentedIn = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $notifications = [];

    /**
     * Changed files per "owner/name#number", shaped like GitHub's REST API.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $files = [];

    /**
     * File contents by blob SHA, for showing the lines around a diff.
     *
     * @var array<string, string>
     */
    private array $blobs = [];

    /**
     * Repositories the user can see, shaped like GitHub's REST API.
     *
     * @var list<array<string, mixed>>
     */
    private array $repositories = [];

    /**
     * Requests to refuse, by a part of their path or GraphQL query.
     *
     * @var list<array{to: string, status: int, times: int}>
     */
    private array $refusals = [];

    /**
     * Requests the fake didn't recognise, e.g. "GET /user/emails". BrowserTestCase fails the test when there are any.
     *
     * @var list<string>
     */
    public array $unhandledRequests = [];

    public function __construct(private readonly string $login = 'octocat') {}

    /**
     * A pull request node with sensible defaults, as GitHub's GraphQL API returns it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function pullRequest(int $number, string $title, array $overrides = []): array
    {
        return githubPullRequestNode(['number' => $number, 'title' => $title, ...$overrides]);
    }

    /**
     * Node fields for a review requested from a user, made on 1 October unless another time is given.
     *
     * @return array<string, mixed>
     */
    public static function requestedFrom(string $login, string $at = '2026-10-01T10:00:00Z'): array
    {
        $reviewer = ['__typename' => 'User', 'login' => $login];

        return [
            'reviewRequests' => ['nodes' => [['requestedReviewer' => $reviewer]]],
            'reviewRequestedEvents' => ['nodes' => [['createdAt' => $at, 'requestedReviewer' => $reviewer]]],
        ];
    }

    /**
     * Node fields for a review that was requested from a user on 1 October and no longer is, because they answered it
     * or the author took it back: GitHub keeps the event and drops the request.
     *
     * @return array<string, mixed>
     */
    public static function onceRequestedFrom(string $login): array
    {
        return ['reviewRequestedEvents' => self::requestedFrom($login)['reviewRequestedEvents']];
    }

    /**
     * Node fields for a review requested from a team, made on 1 October unless given.
     *
     * @return array<string, mixed>
     */
    public static function requestedFromTeam(string $organization, string $slug, string $at = '2026-10-01T10:00:00Z'): array
    {
        $team = ['__typename' => 'Team', 'slug' => $slug, 'name' => Str::headline($slug), 'organization' => ['login' => $organization]];

        return [
            'reviewRequests' => ['nodes' => [['requestedReviewer' => $team]]],
            'reviewRequestedEvents' => ['nodes' => [['createdAt' => $at, 'requestedReviewer' => $team]]],
        ];
    }

    /**
     * Node fields for a review the user submitted on 2 October.
     *
     * @return array<string, mixed>
     */
    public static function reviewedBy(string $login, string $state, string $commit = 'headsha', string $at = '2026-10-02T09:00:00Z'): array
    {
        $review = ['author' => ['login' => $login], 'state' => $state, 'submittedAt' => $at, 'commit' => ['oid' => $commit]];

        return [
            'latestOpinionatedReviews' => ['nodes' => $state === 'COMMENTED' ? [] : [$review]],
            'latestReviews' => ['nodes' => [$review]],
        ];
    }

    /**
     * Node fields for a review the user started on GitHub and hasn't submitted.
     *
     * @return array<string, mixed>
     */
    public static function pendingReviewBy(string $login): array
    {
        return ['pendingReviews' => ['nodes' => [['author' => ['login' => $login]]]]];
    }

    /**
     * A comment in a pull request's conversation, as GitHub's GraphQL API returns it.
     *
     * @return array<string, mixed>
     */
    public static function comment(string $login, string $body): array
    {
        return [
            'id' => 'IC_'.Str::random(8),
            'databaseId' => random_int(1000, 9999),
            'body' => $body,
            'bodyHTML' => '<p>'.e($body).'</p>',
            'createdAt' => '2026-10-03T10:00:00Z',
            'url' => 'https://github.com/acme/api/pull/1#issuecomment-1',
            'author' => ['login' => $login, 'avatarUrl' => null],
        ];
    }

    /**
     * A review thread on a line of the diff, as GitHub's GraphQL API returns it.
     *
     * @param  array<string, mixed>  ...$comments  what comment() returns
     * @return array<string, mixed>
     */
    public static function reviewThread(string $path, int $line, array ...$comments): array
    {
        return [
            'id' => 'PRRT_'.Str::random(8),
            'isResolved' => false,
            'isOutdated' => false,
            'path' => $path,
            'diffSide' => 'RIGHT',
            'line' => $line,
            'originalLine' => $line,
            'comments' => ['nodes' => array_map(fn (array $comment): array => ['diffHunk' => '', ...$comment], $comments)],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    public function withPullRequests(string $repository, array $nodes): self
    {
        foreach ($nodes as $node) {
            $this->pullRequests[$repository][$node['number']] = [...$node, 'url' => "https://github.com/{$repository}/pull/{$node['number']}"];
        }

        return $this;
    }

    /**
     * Merge a pull request, so it leaves the open list and shows as merged after the next sync.
     */
    public function merge(string $repository, int $number): self
    {
        return $this->finish($repository, $number, merged: true);
    }

    /**
     * Close a pull request without merging it, so it leaves the open list after the next sync.
     */
    public function close(string $repository, int $number): self
    {
        return $this->finish($repository, $number, merged: false);
    }

    private function finish(string $repository, int $number, bool $merged): self
    {
        $now = now()->toIso8601ZuluString();

        $this->pullRequests[$repository][$number] = [
            ...$this->pullRequests[$repository][$number],
            'state' => $merged ? 'MERGED' : 'CLOSED',
            'closedAt' => $now,
            'mergedAt' => $merged ? $now : null,
        ];

        return $this;
    }

    public function withTeam(string $organization, string $slug): self
    {
        $this->teams[] = ['organization' => $organization, 'slug' => $slug, 'name' => Str::headline($slug)];

        return $this;
    }

    public function withReviewRequestIn(string $repository): self
    {
        $this->reviewRequestsElsewhere[] = $repository;

        return $this;
    }

    /**
     * Have GitHub's search find a pull request that mentions the user.
     */
    public function withMentionIn(string $repository, int $number): self
    {
        $this->mentionedIn[] = "https://github.com/{$repository}/pull/{$number}";

        return $this;
    }

    /**
     * Have GitHub's search find a pull request the user commented on.
     */
    public function withCommentIn(string $repository, int $number): self
    {
        $this->commentedIn[] = "https://github.com/{$repository}/pull/{$number}";

        return $this;
    }

    /**
     * Add an unread notification thread.
     */
    public function withNotification(string $id, string $reason, string $repository, int $number, string $title, string $updatedAt = '2026-10-13T09:00:00Z'): self
    {
        $this->notifications[] = [
            'id' => $id,
            'reason' => $reason,
            'unread' => true,
            'updated_at' => $updatedAt,
            'subject' => ['title' => $title, 'url' => GithubClient::BASE_URL."/repos/{$repository}/pulls/{$number}", 'type' => 'PullRequest'],
            'repository' => ['full_name' => $repository, 'html_url' => "https://github.com/{$repository}"],
        ];

        return $this;
    }

    /**
     * @param  list<array{filename: string, status?: string, additions?: int, deletions?: int, patch?: string}>  $files
     */
    public function withFiles(string $repository, int $number, array $files): self
    {
        $this->files["{$repository}#{$number}"] = array_map(fn (array $file): array => [
            'status' => 'modified',
            'additions' => 1,
            'deletions' => 0,
            'sha' => sha1($file['filename']),
            ...$file,
        ], $files);

        return $this;
    }

    /**
     * The full text of a changed file, served by the blob SHA withFiles() gives it (unless the file set its own).
     */
    public function withFileContent(string $filename, string $content, ?string $sha = null): self
    {
        $this->blobs[$sha ?? sha1($filename)] = $content;

        return $this;
    }

    public function withRepository(string $fullName, bool $isPrivate = true): self
    {
        [$owner, $name] = explode('/', $fullName);

        $this->repositories[] = [
            'id' => crc32($fullName),
            'owner' => ['login' => $owner],
            'name' => $name,
            'full_name' => $fullName,
            'html_url' => "https://github.com/{$fullName}",
            'default_branch' => 'main',
            'private' => $isPrivate,
            'archived' => false,
            'pushed_at' => '2026-10-10T10:00:00Z',
            'description' => null,
        ];

        return $this;
    }

    /**
     * Refuse the next requests whose path or GraphQL query has a text in it, e.g. "/pulls/101/comments".
     */
    public function refuseNext(string $to, int $status, int $times = 1): self
    {
        $this->refusals[] = ['to' => $to, 'status' => $status, 'times' => $times];

        return $this;
    }

    /**
     * Route every request to api.github.com through this fake.
     */
    public function fake(): self
    {
        Http::fake([GithubClient::BASE_URL.'/*' => fn (Request $request): PromiseInterface => $this->respond($request)]);
        app()->instance(self::class, $this);

        return $this;
    }

    /**
     * What GitHub's issue search finds for the query in the request: review requests, mentions or comments.
     *
     * @return list<array<string, string>>
     */
    private function searchResults(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $search = (string) ($query['q'] ?? '');

        return match (true) {
            str_contains($search, 'review-requested:@me') => array_map(fn (string $repository): array => [
                'repository_url' => GithubClient::BASE_URL."/repos/{$repository}",
            ], $this->reviewRequestsElsewhere),
            str_contains($search, 'mentions:@me') => array_map(fn (string $url): array => ['html_url' => $url], $this->mentionedIn),
            str_contains($search, 'commenter:@me') => array_map(fn (string $url): array => ['html_url' => $url], $this->commentedIn),
            default => [],
        };
    }

    private function respond(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        foreach ($this->refusals as $index => $refusal) {
            if ($refusal['times'] > 0 && str_contains($path === '/graphql' ? (string) $request['query'] : $path, $refusal['to'])) {
                $this->refusals[$index]['times']--;

                return Http::response(['message' => 'Not now'], $refusal['status']);
            }
        }

        return match (true) {
            $path === '/graphql' => $this->graphql($request),
            $path === '/user' => Http::response(
                ['id' => self::USER_ID, 'login' => $this->login, 'name' => 'The Octocat', 'avatar_url' => null],
                200,
                ['X-OAuth-Scopes' => 'repo, read:org, notifications'],
            ),
            $path === '/user/teams' => Http::response(array_map(fn (array $team): array => [
                'organization' => ['login' => $team['organization']],
                'slug' => $team['slug'],
                'name' => $team['name'],
            ], $this->teams)),
            $path === '/search/issues' => Http::response(['items' => $this->searchResults($request)]),
            $path === '/notifications' && $request->method() === 'GET' => Http::response($this->notifications, 200, ['Last-Modified' => 'Tue, 13 Oct 2026 09:00:00 GMT']),
            $path === '/notifications' && $request->method() === 'PUT', str_starts_with($path, '/notifications/threads/') => Http::response(null, 205),
            $path === '/user/repos' => Http::response($this->repositories),
            $path === '/user/orgs' => Http::response([]),
            (bool) preg_match('#^/repos/(.+)/pulls/(\d+)/files$#', $path, $matches) => Http::response($this->changedFiles($matches[1], (int) $matches[2])),
            (bool) preg_match('#^/repos/.+/git/blobs/([0-9a-f]{40})$#', $path, $matches) && isset($this->blobs[$matches[1]]) => Http::response([
                'sha' => $matches[1],
                'size' => strlen($this->blobs[$matches[1]]),
                'encoding' => 'base64',
                'content' => chunk_split(base64_encode($this->blobs[$matches[1]]), 60, "\n"),
            ]),
            (bool) preg_match('#^/repos/(.+)/pulls/(\d+)/reviews$#', $path, $matches) => $this->submitReview($matches[1], (int) $matches[2], $request),
            $request->method() === 'POST' && preg_match('#^/repos/(.+)/pulls/(\d+)/comments$#', $path, $matches) => $this->createReviewComment($matches[1], (int) $matches[2], $request),
            default => $this->unhandled($request, $path),
        };
    }

    /**
     * The changed files, each with a link to it in the newest commit.
     *
     * @return list<array<string, mixed>>
     */
    private function changedFiles(string $repository, int $number): array
    {
        $commit = $this->pullRequests[$repository][$number]['headRefOid'] ?? 'headsha';

        return array_map(fn (array $file): array => [
            ...$file,
            'contents_url' => GithubClient::BASE_URL."/repos/{$repository}/contents/{$file['filename']}?ref={$commit}",
        ], $this->files["{$repository}#{$number}"] ?? []);
    }

    private function unhandled(Request $request, string $path): PromiseInterface
    {
        $this->unhandledRequests[] = "{$request->method()} {$path}";

        return Http::response(['message' => "FakeGithub doesn't handle {$request->method()} {$path}"], 404);
    }

    private function graphql(Request $request): PromiseInterface
    {
        $query = (string) $request['query'];
        $variables = (array) $request['variables'];
        $repository = ($variables['owner'] ?? '').'/'.($variables['name'] ?? '');

        if (str_contains($query, 'pullRequests(states: OPEN')) {
            return Http::response(githubOpenPullRequestsResponse(array_values(array_filter(
                $this->pullRequests[$repository] ?? [],
                fn (array $node): bool => ($node['state'] ?? 'OPEN') === 'OPEN',
            ))));
        }

        if (str_contains($query, 'nodes(ids:')) {
            return $this->nodes((array) $variables['ids']);
        }

        if (str_contains($query, 'viewerViewedState')) {
            return Http::response(['data' => ['repository' => ['pullRequest' => ['files' => [
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                'nodes' => [],
            ]]]]]);
        }

        if (str_contains($query, 'markFileAsViewed')) {
            return Http::response(['data' => ['markFileAsViewed' => ['clientMutationId' => null]]]);
        }

        if (str_contains($query, 'reviewThreads')) {
            $node = $this->pullRequests[$repository][$variables['number']] ?? null;

            return Http::response(['data' => ['repository' => ['pullRequest' => $node === null ? null : [
                'bodyHTML' => '',
                'reviewThreads' => ['nodes' => []],
                'conversation' => ['nodes' => []],
                'reviews' => ['nodes' => []],
                ...$node,
            ]]]]);
        }

        return $this->unhandled($request, '/graphql '.Str::of($query)->squish()->limit(60));
    }

    /**
     * Look pull requests up by node id. Like GitHub, an id it doesn't know comes back as null with a NOT_FOUND error.
     *
     * @param  array<int, mixed>  $ids
     */
    private function nodes(array $ids): PromiseInterface
    {
        $pullRequests = collect($this->pullRequests)->flatten(1)->keyBy('id');
        $nodes = [];
        $errors = [];

        foreach (array_values($ids) as $index => $id) {
            $node = $pullRequests->get($id);
            $nodes[] = $node === null ? null : Arr::only($node, ['id', 'state', 'closedAt', 'mergedAt']);

            if ($node === null) {
                $errors[] = ['type' => 'NOT_FOUND', 'path' => ['nodes', $index], 'message' => "Could not resolve to a node with the global id of '{$id}'."];
            }
        }

        return Http::response(['data' => ['nodes' => $nodes], ...($errors === [] ? [] : ['errors' => $errors])]);
    }

    /**
     * Record a submitted review the way GitHub shows it straight afterwards: the review is there, but the
     * request it answered is still listed for a few seconds.
     */
    private function submitReview(string $repository, int $number, Request $request): PromiseInterface
    {
        $review = [
            'author' => ['login' => $this->login],
            'state' => match ($request['event']) {
                'APPROVE' => 'APPROVED',
                'REQUEST_CHANGES' => 'CHANGES_REQUESTED',
                default => 'COMMENTED',
            },
            'submittedAt' => now()->toIso8601ZuluString(),
            'commit' => ['oid' => $this->pullRequests[$repository][$number]['headRefOid'] ?? 'headsha'],
        ];

        if ($review['state'] !== 'COMMENTED') {
            $this->pullRequests[$repository][$number]['latestOpinionatedReviews']['nodes'] = [$review];
        }

        $this->pullRequests[$repository][$number]['latestReviews']['nodes'] = [$review];

        return Http::response(['id' => 1, 'html_url' => "https://github.com/{$repository}/pull/{$number}#pullrequestreview-1"]);
    }

    /**
     * Start a review thread on the lines the comment is on, so it shows when the conversation is read again.
     */
    private function createReviewComment(string $repository, int $number, Request $request): PromiseInterface
    {
        $threads = $this->pullRequests[$repository][$number]['reviewThreads']['nodes'] ?? [];
        $id = count($threads) + 1;

        $threads[] = [
            ...self::reviewThread($request['path'], $request['line'], self::comment($this->login, $request['body'])),
            'diffSide' => $request['side'],
        ];

        $this->pullRequests[$repository][$number]['reviewThreads']['nodes'] = $threads;

        return Http::response(['id' => $id, 'html_url' => "https://github.com/{$repository}/pull/{$number}#discussion_r{$id}"], 201);
    }

    /**
     * Requests sent to the fake for one path, e.g. "/repos/acme/api/pulls/7/reviews".
     *
     * @return list<array<string, mixed>>
     */
    public function sent(string $method, string $path): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === $method && parse_url($request->url(), PHP_URL_PATH) === $path)
            ->map(fn (array $pair): array => Arr::wrap($pair[0]->data()))
            ->values()
            ->all();
    }
}
