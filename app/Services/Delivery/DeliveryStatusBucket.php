<?php

namespace App\Services\Delivery;

/**
 * Agrupa los 11 estados de una entrega en las categorías que de verdad
 * importan para gestionar el día a día (pedido explícito del usuario:
 * "las entregas debería existir un reporte dividido por lo entregado, lo
 * que está en gestión y las nuevas solicitudes") — misma agrupación
 * reutilizada en el panel admin, el del negocio, el de la cooperativa de
 * motorizados, y la app del motorizado, para que las cuatro cuenten
 * exactamente lo mismo.
 */
class DeliveryStatusBucket
{
    public const NEW = 'new';
    public const MANAGING = 'managing';
    public const DELIVERED = 'delivered';
    public const CLOSED = 'closed';

    public const STATUSES = [
        // Todavía sin un motorizado que la haya aceptado — incluye tanto la
        // que nadie tocó como la que ya tiene una oferta pendiente (el
        // destinatario sigue "esperando que alguien la tome" de un vistazo).
        self::NEW => ['searching_courier'],
        self::MANAGING => ['courier_assigned', 'to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'],
        self::DELIVERED => ['delivered'],
        self::CLOSED => ['cancelled', 'delivery_failed'],
    ];

    public const LABELS = [
        self::NEW => 'Nuevas solicitudes',
        self::MANAGING => 'En gestión',
        self::DELIVERED => 'Entregadas',
        self::CLOSED => 'Canceladas / fallidas',
    ];

    /** @return array<int, string> */
    public static function statusesFor(string $bucket): array
    {
        return self::STATUSES[$bucket] ?? self::STATUSES[self::NEW];
    }

    public static function isValid(?string $bucket): bool
    {
        return $bucket !== null && array_key_exists($bucket, self::STATUSES);
    }

    public static function bucketFor(string $status): string
    {
        foreach (self::STATUSES as $bucket => $statuses) {
            if (in_array($status, $statuses, true)) {
                return $bucket;
            }
        }

        return self::NEW;
    }
}
