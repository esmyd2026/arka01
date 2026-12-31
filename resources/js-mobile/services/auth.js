import { Preferences } from '@capacitor/preferences';
import { SecureStorage } from '@aparajita/capacitor-secure-storage';
import { API_BASE_URL } from '../apiBase';

const TOKEN_KEY = 'arka01_token';
const USER_KEY = 'arka01_user';
const DEVICE_ID_KEY = 'arka01_device_id';

// Pedido explícito del usuario: "la limitante está bien cuando sea de la
// misma plataforma, pero no de dos plataformas diferentes" — este nombre es
// lo que distingue esta app de cualquier otra (ej. la app Flutter de
// motorizados, "Arka01 Motorizados") para la regla de sesión única del
// backend (ver MobileTokenIssuer::issue() y
// EnforceSingleActiveSession::currentAppKey()): entrar acá nunca debe cerrar
// ni bloquear una sesión de otra app distinta de la misma cuenta.
export const DEVICE_NAME = 'Arka01 Conductor';

// El token es lo único sensible acá (roadmap Hito 4: "guardar tokens solo
// en almacenamiento seguro del dispositivo") — va en SecureStorage
// (Keychain en iOS / Keystore en Android, cifrado). El device_id y los
// datos de usuario cacheados no son secretos, así que se quedan en
// @capacitor/preferences (sin cifrar, pero no hace falta que lo esté).

// Limpieza única de una fuga real encontrada probando en el emulador: antes
// de migrar a SecureStorage, el token vivía en @capacitor/preferences (sin
// cifrar) bajo esta misma key. La migración nunca borró esa copia vieja —
// `adb install -r` conserva los datos de la app entre instalaciones, así
// que quedaba un token válido en texto plano en el dispositivo aunque el
// código ya no lo leyera de ahí. Se llama una vez al arrancar (ver
// main.js) para que cualquier instalación que venga de antes de este
// cambio quede limpia.
export async function purgeLegacyPlaintextToken() {
    await Preferences.remove({ key: TOKEN_KEY });
}

export async function getDeviceId() {
    const existing = await Preferences.get({ key: DEVICE_ID_KEY });
    if (existing.value) return existing.value;

    const id = crypto.randomUUID();
    await Preferences.set({ key: DEVICE_ID_KEY, value: id });
    return id;
}

export async function exchangeGoogleCode(code) {
    const response = await fetch(`${API_BASE_URL}/api/v1/auth/google/exchange`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ code }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.errors?.code?.[0] || data.message || 'No se pudo ingresar con Google.');
    return saveSession(data);
}

async function saveSession(data) {
    await SecureStorage.set(TOKEN_KEY, data.token);
    await Preferences.set({ key: USER_KEY, value: JSON.stringify(data.user) });
    return data.user;
}

async function clearSession() {
    await SecureStorage.remove(TOKEN_KEY);
    await Preferences.remove({ key: USER_KEY });
}

export async function login(loginField, password) {
    const deviceId = await getDeviceId();
    const response = await fetch(`${API_BASE_URL}/api/v1/auth/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
            login: loginField,
            password,
            device_id: deviceId,
            device_name: DEVICE_NAME,
            platform: 'android',
        }),
    });

    const data = await response.json();
    if (!response.ok) {
        throw new Error(data.message || 'No se pudo iniciar sesión.');
    }

    return saveSession(data);
}

// `fields` trae account_type, first_name, last_name, email, country_code,
// phone_local, password, password_confirmation y, opcional, ref — la misma
// forma que espera Api\V1\AuthController::register() (que a su vez reusa
// App\Actions\Auth\RegisterUser, igual que el registro web).
export async function register(fields) {
    const deviceId = await getDeviceId();
    const response = await fetch(`${API_BASE_URL}/api/v1/auth/register`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ ...fields, device_id: deviceId, device_name: DEVICE_NAME, platform: 'android' }),
    });

    const data = await response.json();
    if (!response.ok) {
        throw new Error(data.message || 'No se pudo crear la cuenta.');
    }

    return saveSession(data);
}

export async function logout() {
    const token = await getToken();
    if (token) {
        // El logout del servidor revoca el token y desconecta al conductor
        // de su flota si estaba disponible (ver DriverOfflineOnLogout) — si
        // falla la red, igual se limpia la sesión local abajo.
        await fetch(`${API_BASE_URL}/api/v1/auth/logout`, {
            method: 'POST',
            headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
        }).catch(() => {});
    }

    await clearSession();
}

// Devuelve null si la cuenta se borró bien; en caso de error devuelve el
// mensaje (ej. contraseña incorrecta, o de red) sin tocar la sesión local,
// para que la pantalla lo muestre y la persona pueda reintentar.
export async function deleteAccount(password) {
    try {
        const token = await getToken();
        const response = await fetch(`${API_BASE_URL}/api/v1/account`, {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
            body: JSON.stringify({ password }),
        });

        const data = await response.json();
        if (!response.ok) {
            return data.message || 'No se pudo eliminar la cuenta.';
        }

        await clearSession();
        return null;
    } catch (e) {
        return 'No se pudo conectar con el servidor. Prueba de nuevo.';
    }
}

// Catálogo de países administrable desde /admin/paises (pedido explícito
// del usuario: "arka01 debe funcionar en cualquier país") — antes el
// selector de país del registro traía una lista de prefijos fija en el
// bundle de la app. Se cuelga del mismo endpoint público de arranque que ya
// usa la app para versión mínima/mantenimiento (Api\V1\ConfigController),
// en vez de sumar un endpoint nuevo solo para esto. Sin sesión — se llama
// antes de loguearse, en la pantalla de registro.
export async function getCountries() {
    try {
        const response = await fetch(`${API_BASE_URL}/api/v1/config`, {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) return [];
        const data = await response.json();
        return data.countries ?? [];
    } catch {
        return [];
    }
}

// Mismo endpoint de arranque de arriba — número para armar el link "wa.me"
// de "No me llegó el código" (ver Login.vue y
// App\Services\Chatbot\IntentActionHandlers\ResendVerificationCodeHandler,
// mismo patrón que resources/js/Utils/whatsapp.js del lado web). null si el
// negocio todavía no configuró un número.
export async function getWhatsAppBusinessNumber() {
    try {
        const response = await fetch(`${API_BASE_URL}/api/v1/config`, {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) return null;
        const data = await response.json();
        return data.whatsapp_business_number ?? null;
    } catch {
        return null;
    }
}

export async function getToken() {
    const value = await SecureStorage.get(TOKEN_KEY);
    return value ?? null;
}

export async function getStoredUser() {
    const { value } = await Preferences.get({ key: USER_KEY });
    return value ? JSON.parse(value) : null;
}

// Revalida contra la API — el token guardado puede haber sido revocado
// desde otro lado (ej. sesión única cerrándolo al entrar por otro
// dispositivo). Si ya no sirve, limpia la sesión local de una vez.
export async function fetchCurrentUser() {
    const token = await getToken();
    if (!token) return null;

    const response = await fetch(`${API_BASE_URL}/api/v1/auth/me`, {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    });

    if (!response.ok) {
        await clearSession();
        return null;
    }

    const user = await response.json();
    await Preferences.set({ key: USER_KEY, value: JSON.stringify(user) });
    return user;
}

// --- Entrada por teléfono y código -----------------------------------------
// Un solo flujo para entrar y para crear cuenta (Api\V1\PhoneLoginController):
// si el teléfono todavía no tiene cuenta, el servidor crea una de pasajero
// antes de mandar el código. La app ya tenía estos endpoints disponibles pero
// seguía pidiendo correo y contraseña, que es el paso donde más gente
// abandona: hay que inventar y recordar una contraseña para pedir un viaje.

export async function sendLoginCode(login) {
    let response;
    try {
        response = await fetch(`${API_BASE_URL}/api/v1/auth/phone/send-code`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ login }),
        });
    } catch {
        throw new Error('No se pudo conectar con el servidor.');
    }

    const data = await response.json().catch(() => ({}));

    if (response.status === 429) {
        throw new Error('Pediste varios códigos muy seguido. Espera un momento antes de volver a intentar.');
    }
    if (!response.ok) {
        throw new Error(data.errors?.login?.[0] || data.message || 'No se pudo enviar el código.');
    }

    // `debug_code` solo llega con APP_DEBUG=true en el servidor, para poder
    // probar el flujo sin el proveedor de WhatsApp conectado. En producción
    // viene vacío y la pantalla simplemente no lo muestra.
    return { message: data.message, debugCode: data.debug_code ?? null };
}

export async function loginWithCode(login, code) {
    const deviceId = await getDeviceId();

    let response;
    try {
        response = await fetch(`${API_BASE_URL}/api/v1/auth/phone/login`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ login, code, device_id: deviceId, device_name: DEVICE_NAME, platform: 'android' }),
        });
    } catch {
        throw new Error('No se pudo conectar con el servidor.');
    }

    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(data.errors?.code?.[0] || data.message || 'Ese código no es válido o ya venció.');
    }

    return saveSession(data);
}

// Único dato que el flujo por código no pide de entrada: el nombre. Se pregunta
// recién después de entrar, cuando ya hay sesión — así la persona nunca llena
// un formulario antes de saber si la app le sirve.
export async function completeProfileName(firstName, lastName) {
    const token = await getToken();

    let response;
    try {
        response = await fetch(`${API_BASE_URL}/api/v1/auth/phone/complete-profile`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
            body: JSON.stringify({ first_name: firstName, last_name: lastName || null }),
        });
    } catch {
        throw new Error('No se pudo conectar con el servidor.');
    }

    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(data.errors?.first_name?.[0] || data.message || 'No se pudo guardar tu nombre.');
    }

    await Preferences.set({ key: USER_KEY, value: JSON.stringify(data.user) });
    return data.user;
}
