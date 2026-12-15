<?php

namespace Database\Factories;

use App\Generations\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => GenerationStatus::Pending,
            'prompt' => fake()->sentence(),
            'size' => ImageSize::Square,
            'quality' => ImageQuality::Medium,
            'reference_images' => [],
            'estimate_min_nanos' => 50_000_000,
            'estimate_max_nanos' => 90_000_000,
        ];
    }

    public function succeeded(int $costNanos = 100_000_000, ?string $completedAt = null): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Succeeded,
            'provider_id' => 'gen_'.fake()->unique()->bothify('????????????'),
            'provider_cost_nanos' => $costNanos,
            'charge_nanos' => intdiv($costNanos * 125, 100),
            'completed_at' => $completedAt ?? now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Failed,
            'provider_cost_nanos' => 0,
            'charge_nanos' => 0,
            'error_code' => 'generation_failed',
            'error_message' => 'The model could not produce an image.',
            'completed_at' => now(),
        ]);
    }
}
