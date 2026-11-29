import { ref } from 'vue';

// Respuesta inmediata a lo que la persona hace: un aviso corto y una vibración
// breve.
//
// Antes el único acuse de recibo era un texto que aparecía en medio del scroll
// (`error.value`), y muchas acciones que salían bien no decían nada: el
// conductor tocaba "Llegué", la pantalla tardaba un segundo en refrescar y no
// había forma de saber si el toque había entrado. Acá cada acción confirma.

// --- Avisos (toasts) -------------------------------------------------------

export const toasts = ref([]);
let nextId = 1;

/**
 * @param {string} message Texto corto, una sola idea.
 * @param {{ type?: 'success'|'error'|'info', duration?: number, icon?: string }} options
 */
export function showToast(message, options = {}) {
    const id = nextId++;
    const type = options.type ?? 'info';
    // Un error se lee más despacio que una confirmación, y además suele venir
    // con una decisión atrás ("reintento o no"), por eso dura más.
    const duration = options.duration ?? (type === 'error' ? 5200 : 3000);

    toasts.value.push({ id, message, type, icon: options.icon });
    setTimeout(() => dismissToast(id), duration);

    return id;
}

export function dismissToast(id) {
    toasts.value = toasts.value.filter((toast) => toast.id !== id);
}

export const notify = {
    success(message, options) {
        successFeedback();
        return showToast(message, { ...options, type: 'success', icon: options?.icon ?? 'check-circle' });
    },
    error(message, options) {
        alertFeedback();
        return showToast(message, { ...options, type: 'error', icon: options?.icon ?? 'alert' });
    },
    info(message, options) {
        return showToast(message, { ...options, type: 'info' });
    },
};

// --- Vibración -------------------------------------------------------------
// Se usa la API del WebView (navigator.vibrate) en vez de @capacitor/haptics a
// propósito: el plugin nativo obligaría a recompilar el proyecto Android para
// un detalle de confort. Si el dispositivo no la soporta, no pasa nada.

function vibrate(pattern) {
    try {
        navigator.vibrate?.(pattern);
    } catch {
        // Un dispositivo sin motor de vibración no es un error de la app.
    }
}

/** Toque simple: cambié de opción, abrí o cerré algo. */
export function tapFeedback() {
    vibrate(10);
}

/** Salió bien: dos pulsos cortos, se distingue del toque suelto. */
export function successFeedback() {
    vibrate([14, 40, 18]);
}

/** Algo falló o hace falta atención: un pulso largo. */
export function alertFeedback() {
    vibrate(90);
}

/** Paso importante confirmado (recogí al pasajero, completé la carrera). */
export function confirmFeedback() {
    vibrate([18, 50, 18, 50, 28]);
}
