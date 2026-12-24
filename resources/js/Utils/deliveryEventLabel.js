// Historial de una entrega (vertical Delivery) — pedido explícito del
// usuario ("mejora esas etiquetas y ese historial, esos nombres no suenan
// bien"): además de los 11 estados reales (ya traducidos donde se usa este
// archivo, ver STATUS_LABEL de cada pantalla), DeliveryDispatchAdvancer deja
// su propio rastro de "qué pasó durante el despacho automático" con otros
// cuatro nombres de evento que nunca se tradujeron y se veían tal cual
// ("offer_exhausted", "search_expanded"...). Centralizado acá porque
// Admin/Business/Courier Deliveries/Show.vue muestran el mismo historial.
const POOL_LABEL = {
    cooperative: 'la cooperativa',
    public: 'motorizados públicos',
};

/**
 * @param {{ event: string, meta?: Record<string, any> | null }} event
 * @param {Record<string, string>} statusLabel el STATUS_LABEL ya definido en la pantalla que llama (11 estados reales)
 */
export function deliveryEventLabel(event, statusLabel) {
    const meta = event.meta ?? {};
    const rejected = meta.reason === 'rejected';

    switch (event.event) {
        case 'offered':
            return 'Oferta enviada a un motorizado';
        case 'offer_advanced':
            return rejected ? 'Motorizado rechazó, se ofreció a otro' : 'Motorizado no respondió, se ofreció a otro';
        case 'offer_exhausted':
            return rejected ? 'Motorizado rechazó, sin más candidatos en la flota' : 'Motorizado no respondió, sin más candidatos en la flota';
        case 'search_expanded':
            return `Búsqueda ampliada a ${POOL_LABEL[meta.pool] ?? 'otra bolsa'}`;
        case 'cash_settled':
            return 'Motorizado confirmó que ya le entregó el efectivo al negocio';
        default:
            return statusLabel[event.event] ?? event.event;
    }
}
