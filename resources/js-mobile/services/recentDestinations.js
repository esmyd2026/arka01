import { Preferences } from '@capacitor/preferences';

// Destinos recientes para el inicio (ARKA01_Rediseno_UX_Flujo_Carreras.md §4:
// buscador + Casa/Trabajo + guardados + recientes).
//
// Se guardan en el dispositivo y no se leen del historial del servidor por una
// razón concreta: el endpoint /rides/history devuelve la dirección del destino
// pero no sus coordenadas, y sin lat/lng un "reciente" no se puede volver a
// pedir con un toque —habría que escribirlo de nuevo, que es justo lo que este
// atajo evita—. Guardarlos acá también los deja disponibles al instante al
// abrir la app, sin esperar una respuesta de red.
//
// Las rutas que la persona guardó a propósito (Casa, Trabajo…) siguen viniendo
// del servidor, vía services/savedRoutes.js: esas sí son suyas y deben verse en
// cualquier teléfono donde entre.

const KEY = 'arka01_recent_destinations';
const MAX = 5;

export async function getRecentDestinations() {
    try {
        const { value } = await Preferences.get({ key: KEY });
        const parsed = value ? JSON.parse(value) : [];
        return Array.isArray(parsed) ? parsed.filter((item) => item?.lat != null && item?.lng != null) : [];
    } catch {
        return [];
    }
}

/** @param {{ lat: number, lng: number, address: string }} place */
export async function rememberDestination(place) {
    if (!place?.address || place.lat == null || place.lng == null) return;

    const current = await getRecentDestinations();

    // Se compara por dirección: pedir dos veces el mismo lugar no debe llenar
    // la lista con el mismo nombre repetido, y el más reciente va primero.
    const deduped = current.filter((item) => item.address !== place.address);
    deduped.unshift({ lat: place.lat, lng: place.lng, address: place.address });

    await Preferences.set({ key: KEY, value: JSON.stringify(deduped.slice(0, MAX)) });
}
