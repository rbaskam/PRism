<?php

namespace Database\Factories;

use App\Enums\AiTaskStatus;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRun>
 */
class ReviewRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pull_request_id' => PullRequest::factory(),
            'status' => AiTaskStatus::Completed,
            'head_sha' => fn (array $attributes) => PullRequest::find($attributes['pull_request_id'])?->head_sha,
            'prompt' => 'Review the pull request.',
            'summary' => fake()->sentence(),
            'verdict' => 'comment',
            'started_at' => now()->subMinutes(3),
            'finished_at' => now(),
        ];
    }

    /**
     * Indicate that the run is waiting for a queue worker.
     */
    public function queued(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => AiTaskStatus::Queued,
            'summary' => null,
            'verdict' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);
    }

    /**
     * Indicate that Claude is reviewing right now.
     */
    public function running(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => AiTaskStatus::Running,
            'summary' => null,
            'verdict' => null,
            'started_at' => now(),
            'finished_at' => null,
        ]);
    }
}
