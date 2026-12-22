<?php

namespace App\Models;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use Database\Factories\ReviewFindingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An issue Claude raised while reviewing a pull request, and what the user decided to do with it.
 *
 * @property int $id
 * @property int $pull_request_id
 * @property int $review_run_id
 * @property int|null $last_seen_review_run_id
 * @property string $fingerprint
 * @property FindingCategory $category
 * @property FindingSeverity $severity
 * @property string|null $path
 * @property int|null $line
 * @property string $title
 * @property string $body
 * @property string|null $suggestion
 * @property FindingStatus $status
 * @property Carbon|null $resolved_at
 * @property int|null $github_comment_id
 * @property string|null $github_comment_url
 * @property Carbon|null $posted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ReviewFinding extends Model
{
    /** @use HasFactory<ReviewFindingFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'pull_request_id',
        'review_run_id',
        'last_seen_review_run_id',
        'fingerprint',
        'category',
        'severity',
        'path',
        'line',
        'title',
        'body',
        'suggestion',
        'status',
        'resolved_at',
        'github_comment_id',
        'github_comment_url',
        'posted_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => FindingCategory::class,
            'severity' => FindingSeverity::class,
            'status' => FindingStatus::class,
            'line' => 'integer',
            'resolved_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<PullRequest, $this>
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    /**
     * @return BelongsTo<ReviewRun, $this>
     */
    public function reviewRun(): BelongsTo
    {
        return $this->belongsTo(ReviewRun::class);
    }

    /**
     * The latest review that still found it. Its line is from that review's commit.
     *
     * @return BelongsTo<ReviewRun, $this>
     */
    public function lastSeenReviewRun(): BelongsTo
    {
        return $this->belongsTo(ReviewRun::class, 'last_seen_review_run_id');
    }

    /**
     * Build the stable fingerprint used to recognise the same finding across review runs. The line is left out, because
     * new commits move it: when a review raises the same thing in several places of a file, they are told apart by
     * their $occurrence.
     */
    public static function fingerprintFor(?string $path, FindingCategory $category, string $title, int $occurrence = 1): string
    {
        // Letters of any script count, with their marks: a title in Japanese or Hindi is a title too.
        $normalisedTitle = Str::of($title)->lower()->replaceMatches('/[^\p{L}\p{M}\p{N}]+/u', ' ')->squish();

        return sha1(implode('|', [$path ?? '', $category->value, $normalisedTitle, ...($occurrence > 1 ? ["#{$occurrence}"] : [])]));
    }

    /**
     * The commit its line is numbered in: the one Claude last saw it in.
     */
    public function commitSha(): ?string
    {
        return ($this->lastSeenReviewRun ?? $this->reviewRun)->head_sha;
    }

    /**
     * Determine whether the finding has been written to the pull request on GitHub.
     */
    public function isPosted(): bool
    {
        return $this->posted_at !== null;
    }

    /**
     * Remember that the finding is on the pull request, in a comment of its own or as part of a review.
     */
    public function markPosted(?string $url, ?int $commentId = null): void
    {
        $this->update([
            'github_comment_id' => $commentId,
            'github_comment_url' => $url,
            'posted_at' => now(),
            'status' => $this->status === FindingStatus::New ? FindingStatus::Read : $this->status,
        ]);
    }

    /**
     * Render the finding as a GitHub comment body.
     */
    public function toCommentBody(): string
    {
        $body = "**{$this->category->label()} · ".Str::ucfirst($this->severity->value)."** — {$this->title}\n\n{$this->body}";

        if (filled($this->suggestion)) {
            $body .= "\n\n**Suggested fix:**\n{$this->suggestion}";
        }

        return $body;
    }

    /**
     * The finding as GitHub's "create a review" API takes a comment. Only for findings on a line.
     *
     * @return array{path: string, line: int, body: string}
     */
    public function toReviewComment(): array
    {
        return ['path' => (string) $this->path, 'line' => (int) $this->line, 'body' => $this->toCommentBody()];
    }
}
