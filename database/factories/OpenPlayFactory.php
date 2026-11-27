<?php

namespace Database\Factories;

use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayVisibility;
use App\Models\CourtResource;
use App\Models\OpenPlay;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<OpenPlay> */
class OpenPlayFactory extends Factory
{
    public function definition(): array
    {
        return [
            'resource_id' => CourtResource::factory(),
            'created_by_user_id' => User::factory(),
            'reference' => 'OP-'.Str::ulid(),
            'title' => fake()->randomElement(['Saturday Pickleball Open Play', 'Evening Open Court']),
            'description' => fake()->sentence(),
            'starts_at' => now('UTC')->addDays(7),
            'ends_at' => now('UTC')->addDays(7)->addHours(2),
            'timezone' => 'Asia/Manila',
            'price_per_player' => '150.00',
            'capacity' => 16,
            'skill_level' => OpenPlaySkillLevel::Any,
            'visibility' => OpenPlayVisibility::Public,
            'status' => OpenPlayStatus::Draft,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (OpenPlay $openPlay): void {
            $resource = CourtResource::query()->with('venue')->find($openPlay->resource_id);

            if ($resource) {
                $openPlay->organization_id ??= $resource->venue->organization_id;
                $openPlay->venue_id ??= $resource->venue_id;
                $openPlay->sport_id ??= $resource->sport_id;
                $openPlay->timezone ??= $resource->venue->organization?->timezone ?? 'Asia/Manila';
            }
        });
    }

    public function published(): static
    {
        return $this->state(fn () => [
            'status' => OpenPlayStatus::Published,
            'published_at' => now('UTC'),
        ]);
    }
}
