import { reactive } from 'vue';
import { App as CapacitorApp } from '@capacitor/app';
import { Browser } from '@capacitor/browser';
import { DEVICE_NAME, exchangeGoogleCode, getDeviceId } from './auth';
import { API_BASE_URL } from '../apiBase';
import { notify } from './feedback';

// Entrada con Google, en un solo lugar.
//
// Antes esto vivía duplicado adentro de Login.vue y de Register.vue: cada una
// registraba su propio listener de `appUrlOpen` y canjeaba el código por su
// cuenta. Dos problemas reales con eso:
//
// 1. El retorno solo funcionaba si la pantalla que abrió Google seguía
//    montada. Android puede matar la app mientras el navegador está adelante
//    (es una app en segundo plano sin nada que hacer); al volver por el
//    esquema `com.arka01.app://`, la app arranca de cero en la ruta inicial y
//    nadie escuchaba esa URL — la persona veía el login otra vez, sin ningún
//    mensaje, como si no hubiera pasado nada.
// 2. Con las dos pantallas escuchando a la vez, el mismo código de un solo
//    uso se podía canjear dos veces; el segundo intento siempre falla (el
//    servidor lo borra al usarlo, ver Api\V1\AuthController::exchangeGoogleCode())
//    y pisaba el éxito del primero con un error.
//
// Ahora hay un único listener, instalado una vez al arrancar la app desde
// App.vue, y las pantallas solo leen este estado compartido para mostrar el
// spinner y el error.

const DEEP_LINK_PREFIX = 'com.arka01.app://auth/google';

export const googleAuth = reactive({
    /** El botón "Continuar con Google" muestra su spinner mientras esto esté en true. */
    busy: false,
    /** Último motivo por el que no se pudo entrar, para mostrarlo en la pantalla. */
    error: null,
});

let installed = false;
// Mientras se canjea el código no hay que apagar el spinner por el cierre del
// navegador: cerrarlo es justamente lo primero que hace el retorno.
let exchanging = false;

/**
 * `new URL()` entiende esquemas personalizados en Chrome, pero esto no
 * depende de eso: el retorno de Google es el punto más frágil de todo el
 * flujo y quedarse sin leer el código por una diferencia del WebView dejaría
 * a la persona afuera sin ninguna explicación. Si el parser falla, se saca el
 * query a mano.
 */
function readParams(url) {
    try {
        return new URL(url).searchParams;
    } catch {
        const query = url.includes('?') ? url.slice(url.indexOf('?') + 1) : '';
        return new URLSearchParams(query);
    }
}

/**
 * Abre el login de Google en el navegador del sistema (Chrome Custom Tabs en
 * Android). No se puede usar un WebView embebido acá: Google rechaza el OAuth
 * desde WebViews con `disallowed_useragent`.
 *
 * `accountType` solo viaja desde la pantalla de registro — le dice al
 * servidor, para una cuenta de Google nueva, si va a ser conductor o
 * cooperativa (ver GoogleAuthController::callback()).
 */
export async function startGoogleSignIn(accountType = null) {
    googleAuth.busy = true;
    googleAuth.error = null;

    try {
        const params = new URLSearchParams({
            mobile: '1',
            platform: 'android',
            device_id: await getDeviceId(),
            device_name: DEVICE_NAME,
        });
        if (accountType) params.set('account_type', accountType);

        await Browser.open({ url: `${API_BASE_URL}/auth/google/redirect?${params.toString()}` });
    } catch {
        googleAuth.busy = false;
        setError('No se pudo abrir Google. Inténtalo de nuevo.');
    }
}

function setError(message) {
    googleAuth.error = message;
    notify.error(message);
}

/**
 * Procesa la vuelta desde Google. Devuelve true si la URL era de este flujo
 * (así quien llame sabe que ya no tiene que hacer nada más con ella).
 */
async function handleReturn(url, router) {
    if (!url?.startsWith(DEEP_LINK_PREFIX)) return false;

    exchanging = true;
    await Browser.close().catch(() => {});

    const params = readParams(url);
    const code = params.get('code');

    // El servidor vuelve por este mismo esquema pero con `error=` en vez de
    // `code=` cuando Google rechaza el authorization code — vencido, o ya
    // usado porque el navegador reintentó la petición (ver
    // GoogleAuthController::failedGoogleAuth()).
    if (!code) {
        exchanging = false;
        googleAuth.busy = false;
        setError(params.get('error') || 'No se pudo iniciar sesión con Google. Inténtalo de nuevo.');
        return true;
    }

    googleAuth.busy = true;
    googleAuth.error = null;

    try {
        await exchangeGoogleCode(code);
        googleAuth.error = null;
        router.replace({ name: 'home' });
    } catch (e) {
        setError(e.message);
    } finally {
        exchanging = false;
        googleAuth.busy = false;
    }

    return true;
}

/**
 * Se llama una sola vez, desde App.vue, apenas arranca la app. Cubre los dos
 * caminos por los que puede llegar el retorno de Google:
 *
 * - `appUrlOpen`: la app seguía viva en segundo plano (el caso normal).
 * - `getLaunchUrl()`: Android la había matado y el deep link la arranca de
 *   cero — acá el evento de arriba ya pasó antes de que existiera este
 *   listener, así que hay que ir a buscar la URL con la que arrancó.
 */
export async function installGoogleReturnHandler(router) {
    if (installed) return;
    installed = true;

    await CapacitorApp.addListener('appUrlOpen', ({ url }) => {
        handleReturn(url, router);
    });

    // Si la persona cierra el navegador con Atrás sin terminar de entrar,
    // nunca vuelve ningún deep link: sin esto el botón quedaba girando para
    // siempre y la pantalla no aceptaba otro intento.
    await Browser.addListener('browserFinished', () => {
        if (!exchanging) googleAuth.busy = false;
    });

    const launch = await CapacitorApp.getLaunchUrl();
    if (launch?.url) await handleReturn(launch.url, router);
}
