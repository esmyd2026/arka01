// Pila de capas abiertas (hojas, menús, diálogos).
//
// El botón Atrás de Android lo atiende App.vue. Antes, con una hoja abierta,
// Atrás navegaba a la pantalla anterior y dejaba la hoja flotando en el aire —
// o peor, salía de la app. Lo esperado en Android es que Atrás cierre primero
// lo que está encima. Cada capa se anota acá al abrirse y se borra al cerrarse;
// App.vue pregunta por la de más arriba antes de tocar el historial.
const stack = [];

export function pushOverlay(close) {
    stack.push(close);
    return () => {
        const index = stack.lastIndexOf(close);
        if (index >= 0) stack.splice(index, 1);
    };
}

// Devuelve true si había una capa abierta y la cerró; false si no había nada,
// y entonces Atrás sigue su curso normal (navegar o salir de la app).
export function closeTopOverlay() {
    const close = stack.pop();
    if (!close) return false;
    close();
    return true;
}

export function hasOpenOverlay() {
    return stack.length > 0;
}
