<?php

namespace Tests\Unit\Delivery;

use App\Services\Geo\PointInPolygon;
use Tests\TestCase;

/**
 * Punto-en-polígono (vertical Delivery, Fase 8) — ray casting puro, sin
 * base de datos: test unitario aislado, mismo criterio que
 * tests\Unit\PriceCalculatorTest.
 */
class PointInPolygonTest extends TestCase
{
    private function square(): array
    {
        // Cuadrado de 0 a 1 en lat y lng.
        return [
            ['lat' => 0.0, 'lng' => 0.0],
            ['lat' => 0.0, 'lng' => 1.0],
            ['lat' => 1.0, 'lng' => 1.0],
            ['lat' => 1.0, 'lng' => 0.0],
        ];
    }

    public function test_a_point_clearly_inside_the_polygon_is_detected(): void
    {
        $this->assertTrue(PointInPolygon::contains(0.5, 0.5, $this->square()));
    }

    public function test_a_point_clearly_outside_the_polygon_is_not_detected(): void
    {
        $this->assertFalse(PointInPolygon::contains(5.0, 5.0, $this->square()));
    }

    public function test_a_point_just_outside_an_edge_is_not_detected(): void
    {
        $this->assertFalse(PointInPolygon::contains(0.5, 1.1, $this->square()));
        $this->assertFalse(PointInPolygon::contains(1.1, 0.5, $this->square()));
    }

    public function test_fewer_than_three_points_never_contains_anything(): void
    {
        $this->assertFalse(PointInPolygon::contains(0.5, 0.5, [['lat' => 0, 'lng' => 0], ['lat' => 1, 'lng' => 1]]));
    }

    public function test_a_concave_polygon_correctly_excludes_its_notch(): void
    {
        // "C" shape: a big square with a notch cut out of the right side.
        $polygon = [
            ['lat' => 0.0, 'lng' => 0.0],
            ['lat' => 0.0, 'lng' => 2.0],
            ['lat' => 2.0, 'lng' => 2.0],
            ['lat' => 2.0, 'lng' => 0.0],
            ['lat' => 1.5, 'lng' => 0.0],
            ['lat' => 1.5, 'lng' => 1.5],
            ['lat' => 0.5, 'lng' => 1.5],
            ['lat' => 0.5, 'lng' => 0.0],
        ];

        // Dentro del cuerpo principal (arriba de la "muesca").
        $this->assertTrue(PointInPolygon::contains(1.8, 1.0, $polygon));
        // Dentro de la muesca recortada (debería quedar afuera).
        $this->assertFalse(PointInPolygon::contains(1.0, 0.2, $polygon));
    }
}
