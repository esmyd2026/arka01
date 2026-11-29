// Estimación de tarifa para mostrar en las tarjetas de conductor, antes de
// pedir la carrera (ARKA01_Rediseno_UX_Flujo_Carreras.md §8 y §33: la tarjeta
// debe responder "¿cuánto cuesta?" sin abrir detalles).
//
// IMPORTANTE: esto es un PISO, no el precio final, y por eso se muestra siempre
// como "desde". El precio real lo calcula el servidor
// (App\Services\PriceCalculator::suggestedPrice()) y puede ser mayor por tres
// cosas que la app no puede conocer sin pedirlas: la tarifa mínima de la
// plataforma por país, el recargo nocturno o de hora pico, y el cargo por el
// trayecto de recogida del conductor. Todas esas SUMAN, nunca restan, así que
// el valor de acá nunca queda por encima del que se va a cobrar.
//
// Lo único que sí se replica es el margen fijo de distancia
// (PriceCalculator::DISTANCE_PADDING_KM) y el redondeo hacia arriba a los 10
// centavos, porque son constantes del propio cálculo y omitirlos daría un piso
// más bajo de lo necesario.

/** Mismo valor que App\Services\PriceCalculator::DISTANCE_PADDING_KM. */
const DISTANCE_PADDING_KM = 0.8;

/** Mismo criterio que App\Services\PriceCalculator::roundUpToDime(). */
function roundUpToDime(amount) {
    return Math.ceil(Number(amount.toFixed(4)) * 10) / 10;
}

/**
 * @param {number|null} distanceKm Distancia de la ruta (la que calculó el mapa).
 * @param {number|null} ratePerKm Tarifa por kilómetro declarada por el conductor.
 * @returns {number|null} Piso estimado, o null si falta algún dato.
 */
export function estimatedFareFloor(distanceKm, ratePerKm) {
    const distance = Number(distanceKm);
    const rate = Number(ratePerKm);

    if (!Number.isFinite(distance) || !Number.isFinite(rate) || distance <= 0 || rate <= 0) {
        return null;
    }

    return roundUpToDime((distance + DISTANCE_PADDING_KM) * rate);
}
