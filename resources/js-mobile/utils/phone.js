// Número de teléfono local según las reglas del país (catálogo administrable
// desde /admin/paises, servido por GET /api/v1/config).
//
// Falla real reportada por el usuario: "en Ecuador son 10 dígitos incluyendo el
// que en sí es el +593". El número ecuatoriano se escribe 0988492339, pero el
// formato internacional no lleva ese cero: +593988492339. La app componía
// `prefijo + lo escrito` sin quitarlo, así que quien escribía su número como
// siempre terminaba mandando +5930988492339.
//
// Eso no era solo un número mal formado: en el login por teléfono,
// `User::findByLoginIdentifier()` no encuentra esa variante, y
// `firstOrCreatePendingPhoneAccount()` entonces **crea una cuenta nueva** en vez
// de entrar a la que ya existe.
//
// El backend ya resuelve esto cuando recibe `country_code` y `phone_local` por
// separado (App\Rules\ValidPhoneNumberLocal::normalize()), pero el login por
// código manda un solo campo `login` ya compuesto, así que la normalización
// tiene que pasar acá antes de enviarlo.

/**
 * Deja solo dígitos y quita el cero inicial si el país lo descarta.
 *
 * @param {string} input Lo que escribió la persona.
 * @param {{ strips_leading_zero?: boolean }|null} country Fila del país.
 */
export function normalizeLocalPhone(input, country) {
    const digits = String(input ?? '').replace(/\D/g, '');

    if (country?.strips_leading_zero && digits.startsWith('0')) {
        return digits.slice(1);
    }

    return digits;
}

/** Número internacional listo para mandar al backend. */
export function composeInternationalPhone(input, country) {
    return `${country?.phone_prefix ?? ''}${normalizeLocalPhone(input, country)}`;
}

/**
 * Valida contra la expresión del propio país (Ecuador: ^9\d{8}$). Si el país no
 * tiene una configurada, se exige un mínimo razonable en vez de inventar un
 * formato que el backend no declaró.
 */
export function isValidLocalPhone(input, country) {
    const local = normalizeLocalPhone(input, country);
    if (!local) return false;

    const pattern = country?.phone_local_regex;
    if (!pattern) return local.length >= 7;

    try {
        return new RegExp(pattern).test(local);
    } catch {
        // Una expresión mal cargada desde el admin no puede dejar a nadie sin
        // poder entrar: se cae al mínimo genérico.
        return local.length >= 7;
    }
}

/** Texto de ayuda bajo el campo, con la aclaración del cero cuando aplica. */
export function phoneHelp(country) {
    const parts = [];
    if (country?.phone_format_hint) parts.push(country.phone_format_hint);
    if (country?.strips_leading_zero) parts.push('si lo escribes con 0 adelante, lo quitamos solo');

    return parts.length ? parts.join(' · ') : 'Escribe tu número sin el código de país';
}

/**
 * Handler de `@input` para cualquier campo de teléfono: deja solo dígitos y
 * corrige el valor del input en el acto.
 *
 * La corrección explícita del `event.target.value` hace falta porque, cuando el
 * valor filtrado coincide con el que Vue ya tenía (escribir una letra sobre un
 * número válido), el binding no vuelve a pintar el input y el caracter inválido
 * se queda visible aunque el modelo esté limpio.
 *
 * @returns {string} Los dígitos, listos para asignar al modelo.
 */
export function filterPhoneInput(event, max = 15) {
    const digits = String(event.target.value ?? '').replace(/\D/g, '').slice(0, max);
    if (event.target.value !== digits) event.target.value = digits;

    return digits;
}
