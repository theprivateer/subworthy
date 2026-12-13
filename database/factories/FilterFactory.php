<?php

namespace Database\Factories;

use App\Models\Filter;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Filter>
 */
class FilterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'subscription_id' => Subscription::factory(),
            'field' => fake()->randomElement(array_keys(Filter::FIELDS)),
            'operator' => fake()->randomElement(Filter::OPERATORS),
            'pattern' => fake()->word(),
        ];
    }
}
