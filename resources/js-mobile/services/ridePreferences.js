import { Preferences } from '@capacitor/preferences';

// Preferencias del viaje que se recuerdan entre carreras
// (ARKA01_Rediseno_UX_Flujo_Carreras.md §18: "guardar el último método
// utilizado... no convertir la elección de pago en una pantalla obligatoria
// cada vez").
//
// Van en @capacitor/preferences y no en el servidor a propósito: es una
// comodidad del dispositivo, no un dato de la cuenta, y así está disponible al
// instante cuando se abre la pantalla de pedido —sin esperar una respuesta de
// red— que es justo cuando hace falta.

const PAYMENT_METHOD_KEY = 'arka01_last_payment_method';
const VALID_METHODS = ['efectivo', 'transferencia'];

export async function getLastPaymentMethod() {
    const { value } = await Preferences.get({ key: PAYMENT_METHOD_KEY });
    return VALID_METHODS.includes(value) ? value : 'efectivo';
}

export async function rememberPaymentMethod(method) {
    if (!VALID_METHODS.includes(method)) return;
    await Preferences.set({ key: PAYMENT_METHOD_KEY, value: method });
}
