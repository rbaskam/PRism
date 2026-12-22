<?php

namespace Database\Factories;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Models\ReviewFinding;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewFinding>
 */
class ReviewFindingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $category = fake()->randomElement(FindingCategory::cases());
        $path = 'app/'.fake()->word().'.php';
        $title = fake()->sentence(5);
        $pullRequestOfTheReview = fn (array $attributes) => ReviewRun::find($attributes['review_run_id'])->pull_request_id;

        return [
            // A finding given a pull request comes from a review of that one.
            'review_run_id' => fn (array $attributes) => $attributes['pull_request_id'] === $pullRequestOfTheReview
                ? ReviewRun::factory()
                : ReviewRun::factory()->state(['pull_request_id' => value($attributes['pull_request_id'])]),
            'pull_request_id' => $pullRequestOfTheReview,
            'fingerprint' => ReviewFinding::fingerprintFor($path, $category, $title),
            'category' => $category,
            'severity' => fake()->randomElement(FindingSeverity::cases()),
            'path' => $path,
            'line' => fake()->numberBetween(1, 300),
            'title' => $title,
            'body' => fake()->paragraph(),
            'status' => FindingStatus::New,
        ];
    }
}
