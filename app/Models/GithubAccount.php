<?php

namespace App\Models;

use App\Enums\GithubTokenSource;
use Database\Factories\GithubAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The GitHub account the desktop app is connected to. The app is single-user, so there is at most one row.
 *
 * @property int $id
 * @property int $github_id
 * @property string $login
 * @property string|null $name
 * @property string|null $avatar_url
 * @property string $token
 * @property GithubTokenSource $token_source
 * @property list<string>|null $scopes
 * @property list<array{organization: string, slug: string, name: string}>|null $teams
 * @property Carbon|null $teams_synced_at
 * @property string|null $notifications_last_modified
 * @property Carbon|null $notifications_polled_at
 * @property list<string>|null $untracked_review_requests
 * @property list<string>|null $mentioned_in
 * @property list<string>|null $commented_in
 * @property Carbon|null $token_rejected_at When GitHub stopped accepting the token; null while it works.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class GithubAccount extends Model
{
    /** @use HasFactory<GithubAccountFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'github_id',
        'login',
        'name',
        'avatar_url',
        'token',
        'token_source',
        'scopes',
        'teams',
        'teams_synced_at',
        'notifications_last_modified',
        'notifications_polled_at',
        'untracked_review_requests',
        'mentioned_in',
        'commented_in',
        'token_rejected_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'token_source' => GithubTokenSource::class,
            'scopes' => 'array',
            'teams' => 'array',
            'teams_synced_at' => 'datetime',
            'notifications_polled_at' => 'datetime',
            'untracked_review_requests' => 'array',
            'mentioned_in' => 'array',
            'commented_in' => 'array',
            'token_rejected_at' => 'datetime',
        ];
    }

    /**
     * Get the connected account, if GitHub has been connected.
     */
    public static function current(): ?self
    {
        return static::query()->latest('id')->first();
    }

    /**
     * GitHub refused the token (it expired or was revoked), so nothing syncs until the user reconnects. Ignored when
     * they already have: the refusal was for the token this copy of the account was loaded with.
     */
    public function markTokenRejected(): void
    {
        $current = $this->fresh();

        if ($current !== null && $current->token_rejected_at === null && $current->token === $this->token) {
            $current->update(['token_rejected_at' => now()]);
        }
    }

    /**
     * GitHub accepted the token.
     */
    public function markTokenAccepted(): void
    {
        if ($this->token_rejected_at !== null) {
            $this->update(['token_rejected_at' => null]);
        }
    }

    /**
     * Determine whether the user belongs to the given team.
     */
    public function isMemberOfTeam(string $organization, string $slug): bool
    {
        return collect($this->teams ?? [])->contains(
            fn (array $team): bool => strcasecmp($team['organization'], $organization) === 0
                && strcasecmp($team['slug'], $slug) === 0,
        );
    }
}
