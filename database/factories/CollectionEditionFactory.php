<?php

namespace Database\Factories;

use App\Models\CollectionEdition;
use App\Models\EventCollection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollectionEdition>
 */
class CollectionEditionFactory extends Factory
{
    protected $model = CollectionEdition::class;

    public function definition(): array
    {
        return [
            'collection_id' => EventCollection::factory(),
            'name' => (string) $this->faker->numberBetween(2020, 2030),
        ];
    }
}
