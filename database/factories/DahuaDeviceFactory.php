<?php

namespace Database\Factories;

use App\Models\DahuaDevice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DahuaDevice> */
class DahuaDeviceFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->word(),
            'device_type' => 'unknown',
            'snapshot_base_url' => 'http://' . fake()->unique()->domainWord() . '.test',
            'snapshot_username' => 'snapshot-user',
            'snapshot_password' => 'snapshot-password',
            'is_active' => true,
        ];
    }
}
