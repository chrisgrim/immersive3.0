<?php

namespace Database\Factories;

use App\Models\EventCollection;
use App\Models\Organizer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<EventCollection>
 */
class EventCollectionFactory extends Factory
{
    protected $model = EventCollection::class;

    public function definition(): array
    {
        $name = $this->faker->unique()->words(2, true).' Festival';

        return [
            'kind' => EventCollection::KIND_FESTIVAL,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'editor_organizer_id' => Organizer::factory(),
        ];
    }

    /** Everything Immersive's own (/series/...): no organizer. */
    public function collection(): static
    {
        return $this->state(['kind' => EventCollection::KIND_COLLECTION, 'editor_organizer_id' => null]);
    }
}
