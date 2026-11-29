<?php

namespace Database\Factories;

use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourierProfile>
 */
class CourierProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'vehicle_type' => 'moto',
            'vehicle_plate' => strtoupper(fake()->bothify('???-###')),
            'rate_per_km' => fake()->randomFloat(2, 0.2, 0.8),
            'accepts_cash' => true,
            'accepts_transfer' => fake()->boolean(),
            'is_available' => true,
            // Mismo criterio que DriverProfileFactory: is_available +
            // location_updated_at van siempre juntos, si no el perfil queda
            // "stale" desde el vamos (CourierProfile::isStale()).
            'location_updated_at' => now(),
            'is_public' => false,
            'verification_status' => 'approved',
            // El código de invitación se genera solo (CourierProfile::booted()).
        ];
    }
}
