<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Delivery>
 */
class DeliveryFactory extends Factory
{
    protected $model = Delivery::class;

    public function definition(): array
    {
        return [
            'business_id' => Business::factory(),
            'created_by_user_id' => User::factory(),
            'origin_lat' => -0.1807,
            'origin_lng' => -78.4678,
            'origin_address' => 'Av. Amazonas',
            'destination_lat' => -0.2100,
            'destination_lng' => -78.5000,
            'destination_address' => 'Calle Falsa 123',
            'recipient_name' => fake()->name(),
            'recipient_phone' => '0991234567',
            'distance_km' => 4.84,
            'status' => 'created',
        ];
    }
}
