<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Browser } from '@capacitor/browser';
import {
    completeProfileName,
    getCountries,
    getWhatsAppBusinessNumber,
    login,
    loginWithCode,
    sendLoginCode,
} from '../services/auth';
import { googleAuth, startGoogleSignIn } from '../services/googleAuth';
import { API_BASE_URL } from '../apiBase';
import MobileBrand from '../components/MobileBrand.vue';
import MobileThemeToggle from '../components/MobileThemeToggle.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import CodeInput from '../components/ui/CodeInput.vue';
import { notify, successFeedback } from '../services/feedback';
import { composeInternationalPhone, filterPhoneInput, isValidLocalPhone, phoneHelp } from '../utils/phone';
// Copia liviana (JPEG, redimensionada) solo para el bundle móvil: el original
// PNG del sitio web pesa ~625 KB y acá se ve detrás de un degradado oscuro,
// así que la compresión agresiva no se nota.
import backgroundUrl from '../assets/img/fondo-login.jpg';
import { APP_VERSION } from '../version';

// Entrada a la app, rehecha alrededor del número de teléfono.
//
// Antes esta pantalla pedía "teléfono, correo o usuario" + contraseña, y crear
// cuenta era otro formulario de tres pasos con contraseña y confirmación. Para
// pedir un viaje eso es demasiado: hay que inventar una contraseña, recordarla
// y, si se olvida, salir de la app a recuperarla por correo.
//
// El servidor ya resolvía esto y la app no lo estaba usando: /auth/phone/
// send-code crea la cuenta de pasajero si el número todavía no tiene una, así
// que entrar y registrarse son el mismo camino — número, código, nombre. La
// contraseña queda como alternativa (quien ya la tiene la sigue usando) y el
// registro completo queda para conductor y cooperativa, que sí necesitan
// elegir rol y cargar más datos.
const router = useRouter();

// phone → code → name  |  password (camino alternativo)
// La web presenta primero el acceso clásico; el acceso por código de WhatsApp
// sigue disponible desde el enlace inferior y conserva todo su flujo.
const step = ref('password');

const countryCode = ref('+593');
const countryCodes = ref(['+593']);
const countries = ref([]);
const phoneLocal = ref('');
const code = ref('');
const codeInvalid = ref(false);
const firstName = ref('');
const lastName = ref('');

const loginField = ref('');
const password = ref('');
const showPassword = ref(false);

const error = ref(null);
const loading = ref(false);
const resendIn = ref(0);
const whatsappBusinessNumber = ref(null);

// Pedido explícito del usuario: si el código por WhatsApp no llega,
// escribirle al bot con "No me llegó el código" abre la ventana de 24h y se
// lo manda como texto libre — ver
// App\Services\Chatbot\IntentActionHandlers\ResendVerificationCodeHandler
// (mismo patrón que resources/js/Utils/whatsapp.js::buildResendCodeWhatsAppUrl
// del lado web).
const resendCodeWhatsAppUrl = computed(() => (whatsappBusinessNumber.value
    ? `https://wa.me/${whatsappBusinessNumber.value}?text=${encodeURIComponent('No me llegó el código')}`
    : null));

// Capacitor Browser en vez de <a href target="_blank">: un link plano
// dentro del WebView empaquetado no garantiza abrir la app nativa de
// WhatsApp (mismo motivo que startGoogleSignIn() en services/googleAuth.js).
function openResendCodeWhatsApp() {
    if (resendCodeWhatsAppUrl.value) Browser.open({ url: resendCodeWhatsAppUrl.value });
}

let resendTimer = null;

// País elegido, con sus reglas (prefijo, expresión del número local y si
// descarta el cero inicial). Ver utils/phone.js para el detalle del problema
// que esto resuelve.
const country = computed(() => countries.value.find((item) => item.phone_prefix === countryCode.value) ?? null);
const fullPhone = computed(() => composeInternationalPhone(phoneLocal.value, country.value ?? { phone_prefix: countryCode.value }));
const phoneReady = computed(() => isValidLocalPhone(phoneLocal.value, country.value));
const phoneHint = computed(() => phoneHelp(country.value));
// El error se muestra mientras escribe, no al tocar Continuar: con el teclado
// abierto, el mensaje debajo del campo es lo único visible.
const phoneError = computed(() => (phoneLocal.value && !phoneReady.value
    ? `Revisa el número: ${country.value?.phone_format_hint ?? 'formato no válido'}`
    : null));

// Falla real reportada por el usuario (captura del campo con
// "988492339dddddd"): inputmode="numeric" es solo una sugerencia de teclado —
// con teclado físico, en el emulador o pegando texto entran letras igual.
function onPhoneInput(event) {
    phoneLocal.value = filterPhoneInput(event);
}

const shownError = computed(() => error.value ?? googleAuth.error);

function fail(message) {
    error.value = message;
    notify.error(message);
}

// La vuelta de Google deja su error en el servicio compartido, no en esta
// pantalla: cualquier intento nuevo tiene que limpiar los dos.
function clearError() {
    error.value = null;
    googleAuth.error = null;
}

// --- Paso 1: número -------------------------------------------------------

async function requestCode() {
    if (!phoneReady.value) return;
    loading.value = true;
    clearError();

    try {
        await sendLoginCode(fullPhone.value);
        code.value = '';
        codeInvalid.value = false;
        step.value = 'code';
        startResendCountdown();
        notify.success('Te enviamos un código por WhatsApp.');
    } catch (e) {
        fail(e.message);
    } finally {
        loading.value = false;
    }
}

function startResendCountdown() {
    // El endpoint admite 3 envíos por minuto: el contador evita que la persona
    // toque "Reenviar" tres veces seguidas y se quede bloqueada sin entender.
    resendIn.value = 30;
    clearInterval(resendTimer);
    resendTimer = window.setInterval(() => {
        resendIn.value -= 1;
        if (resendIn.value <= 0) clearInterval(resendTimer);
    }, 1000);
}

// --- Paso 2: código -------------------------------------------------------

async function submitCode() {
    if (code.value.length < 6 || loading.value) return;
    loading.value = true;
    clearError();
    codeInvalid.value = false;

    try {
        const user = await loginWithCode(fullPhone.value, code.value);
        successFeedback();

        // Cuenta recién creada por este mismo flujo: falta el nombre. Se
        // pregunta ya con sesión abierta, no antes de entrar.
        if (user.needs_profile_completion) {
            step.value = 'name';
            return;
        }

        router.replace({ name: 'home' });
    } catch (e) {
        codeInvalid.value = true;
        code.value = '';
        fail(e.message);
    } finally {
        loading.value = false;
    }
}

// --- Paso 3: nombre (solo cuentas nuevas) ---------------------------------

async function saveName() {
    if (!firstName.value.trim() || loading.value) return;
    loading.value = true;
    clearError();

    try {
        await completeProfileName(firstName.value.trim(), lastName.value.trim());
        successFeedback();
        router.replace({ name: 'home' });
    } catch (e) {
        fail(e.message);
    } finally {
        loading.value = false;
    }
}

// --- Camino alternativo: correo/usuario y contraseña ----------------------

async function submitPassword() {
    if (!loginField.value || !password.value || loading.value) return;
    loading.value = true;
    clearError();

    try {
        await login(loginField.value, password.value);
        router.replace({ name: 'home' });
    } catch (e) {
        fail(e.message);
    } finally {
        loading.value = false;
    }
}

// --- Google ---------------------------------------------------------------
// Abrir el navegador y procesar la vuelta viven en services/googleAuth.js:
// el retorno se escucha en la raíz de la app (App.vue), no acá, porque
// Android puede matar la app mientras el navegador está adelante y entonces
// esta pantalla ni siquiera existe cuando llega el deep link. Esta vista solo
// lee el estado compartido para el spinner y el mensaje de error.
const googleLoading = computed(() => googleAuth.busy);

function openExternal(path) {
    Browser.open({ url: `${API_BASE_URL}${path}` });
}

onMounted(async () => {
    // Catálogo de países administrable desde /admin/paises (pedido explícito
    // del usuario: "arka01 debe funcionar en cualquier país").
    const list = await getCountries();
    if (list.length) {
        countries.value = list;
        countryCodes.value = list.map((item) => item.phone_prefix);
        countryCode.value = (list.find((item) => item.is_default) ?? list[0]).phone_prefix;
    }
    whatsappBusinessNumber.value = await getWhatsAppBusinessNumber();
});

onBeforeUnmount(() => {
    clearInterval(resendTimer);
});
</script>

<template>
    <main class="auth">
        <!-- Mitad superior: marca sobre la foto. Ocupa menos alto cuando el
             teclado está abierto (ver la media query de abajo), para que el
             panel con los campos no quede aplastado. -->
        <section
            class="auth__hero"
            :style="{ backgroundImage: `linear-gradient(rgba(4,28,21,.55),rgba(4,20,15,.88)),url('${backgroundUrl}')` }"
        >
            <div class="auth__hero-top">
                <MobileThemeToggle />
            </div>
            <div class="auth__brand">
                <MobileBrand />
                <p>Movilidad de confianza</p>
            </div>
        </section>

        <section class="auth__panel">
            <!-- PASO 1: número de teléfono -->
            <form v-if="step === 'phone'" class="auth__form" @submit.prevent="requestCode">
                <header class="auth__head">
                    <h1 class="ui-title">Ingresa o crea tu cuenta</h1>
                    <p class="ui-dim">Con tu número alcanza. Te enviamos un código para confirmar que eres tú.</p>
                </header>

                <label class="mobile-field">
                    <span>Número de teléfono</span>
                    <div class="phone-row">
                        <select v-model="countryCode" class="mobile-input phone-row__code" aria-label="Código de país">
                            <option v-for="prefix in countryCodes" :key="prefix" :value="prefix">{{ prefix }}</option>
                        </select>
                        <input
                            :value="phoneLocal"
                            class="mobile-input"
                            type="tel"
                            inputmode="numeric"
                            autocomplete="tel-national"
                            :placeholder="country?.strips_leading_zero ? '0988492339' : '988492339'"
                            enterkeyhint="send"
                            maxlength="15"
                            @input="onPhoneInput"
                        >
                    </div>
                    <small class="field-help">{{ phoneHint }}</small>
                </label>

                <p v-if="phoneError" class="field-error">{{ phoneError }}</p>

                <p v-if="shownError" class="mobile-alert" role="alert">{{ shownError }}</p>

                <AppButton type="submit" size="lg" block :loading="loading" :disabled="!phoneReady" icon-right="arrow-right">
                    Continuar
                </AppButton>

                <div class="auth__divider"><span /><small>O CONTINÚA CON</small><span /></div>

                <button class="google-btn" type="button" :disabled="googleLoading" @click="startGoogleSignIn()">
                    <span v-if="googleLoading" class="mobile-spinner" />
                    <svg v-else viewBox="0 0 24 24" aria-hidden="true">
                        <path fill="#4285F4" d="M21.6 12.2c0-.7-.1-1.4-.2-2H12v3.8h5.4a4.6 4.6 0 0 1-2 3v2.5h3.2c1.9-1.8 3-4.3 3-7.3Z" />
                        <path fill="#34A853" d="M12 22c2.7 0 5-.9 6.6-2.4L15.4 17c-.9.6-2 1-3.4 1a5.8 5.8 0 0 1-5.5-4H3.2v2.6A10 10 0 0 0 12 22Z" />
                        <path fill="#FBBC05" d="M6.5 14a6 6 0 0 1 0-4V7.4H3.2A10 10 0 0 0 2 12c0 1.6.4 3.2 1.2 4.6L6.5 14Z" />
                        <path fill="#EA4335" d="M12 6c1.5 0 2.8.5 3.8 1.5l2.9-2.8A9.7 9.7 0 0 0 12 2a10 10 0 0 0-8.8 5.4L6.5 10A5.8 5.8 0 0 1 12 6Z" />
                    </svg>
                    Google
                </button>

                <button type="button" class="auth__link" @click="step = 'password'">
                    <AppIcon name="lock" :size="15" />
                    Entrar con correo y contraseña
                </button>

                <p class="auth__aside">
                    ¿Eres conductor o cooperativa?
                    <RouterLink :to="{ name: 'register' }">Registra tu cuenta</RouterLink>
                </p>
            </form>

            <!-- PASO 2: código de 6 dígitos -->
            <form v-else-if="step === 'code'" class="auth__form" @submit.prevent="submitCode">
                <header class="auth__head">
                    <button type="button" class="auth__back" @click="step = 'phone'">
                        <AppIcon name="chevron-left" :size="16" /> Cambiar número
                    </button>
                    <h1 class="ui-title">Escribe el código</h1>
                    <p class="ui-dim">Lo enviamos por WhatsApp a <strong class="ui-num">{{ fullPhone }}</strong>.</p>
                </header>

                <CodeInput v-model="code" :invalid="codeInvalid" :disabled="loading" @complete="submitCode" />

                <p v-if="shownError" class="mobile-alert" role="alert">{{ shownError }}</p>

                <AppButton type="submit" size="lg" block :loading="loading" :disabled="code.length < 6">
                    Confirmar
                </AppButton>

                <button
                    type="button"
                    class="auth__link"
                    :disabled="resendIn > 0 || loading"
                    @click="requestCode"
                >
                    <AppIcon name="refresh" :size="15" />
                    {{ resendIn > 0 ? `Reenviar en ${resendIn}s` : 'Reenviar el código' }}
                </button>

                <!-- Si el código no llega por la plantilla de WhatsApp (puede
                     fallar por configuración de Meta), escribirle al bot con
                     "No me llegó el código" abre la ventana de 24h y el bot
                     lo manda como texto libre, sin depender de la plantilla. -->
                <button
                    v-if="resendCodeWhatsAppUrl"
                    type="button"
                    class="auth__whatsapp-link"
                    @click="openResendCodeWhatsApp"
                >
                    Escribirle al WhatsApp de Arka01: "No me llegó el código" →
                </button>
            </form>

            <!-- PASO 3: nombre, solo para cuentas nuevas -->
            <form v-else-if="step === 'name'" class="auth__form" @submit.prevent="saveName">
                <header class="auth__head">
                    <span class="auth__welcome"><AppIcon name="check-circle" :size="22" /></span>
                    <h1 class="ui-title">¡Listo! ¿Cómo te llamas?</h1>
                    <p class="ui-dim">Tu conductor verá este nombre cuando acepte el viaje.</p>
                </header>

                <div class="name-grid">
                    <label class="mobile-field">
                        <span>Nombre</span>
                        <input v-model="firstName" class="mobile-input" autocomplete="given-name" placeholder="Tu nombre">
                    </label>
                    <label class="mobile-field">
                        <span>Apellido</span>
                        <input v-model="lastName" class="mobile-input" autocomplete="family-name" placeholder="Opcional">
                    </label>
                </div>

                <p v-if="shownError" class="mobile-alert" role="alert">{{ shownError }}</p>

                <AppButton type="submit" size="lg" block :loading="loading" :disabled="!firstName.trim()" icon-right="arrow-right">
                    Empezar a usar Arka01
                </AppButton>
            </form>

            <!-- Camino alternativo: contraseña -->
            <form v-else class="auth__form" @submit.prevent="submitPassword">
                <header class="auth__head">
                    <button type="button" class="auth__back" @click="step = 'phone'">
                        <AppIcon name="chevron-left" :size="16" /> Entrar con mi número
                    </button>
                    <h1 class="ui-title">Correo y contraseña</h1>
                    <p class="ui-dim">También sirve tu teléfono o tu nombre de usuario.</p>
                </header>

                <label class="mobile-field">
                    <span>Teléfono, correo o usuario</span>
                    <div class="field-icon">
                        <AppIcon name="user" :size="18" />
                        <input
                            v-model="loginField"
                            class="mobile-input"
                            autocomplete="username"
                            autocapitalize="none"
                            placeholder="Tu correo, teléfono o usuario"
                        >
                    </div>
                </label>

                <label class="mobile-field">
                    <span>Contraseña</span>
                    <div class="field-icon">
                        <AppIcon name="lock" :size="18" />
                        <input
                            v-model="password"
                            class="mobile-input"
                            :type="showPassword ? 'text' : 'password'"
                            autocomplete="current-password"
                            placeholder="Tu contraseña"
                            enterkeyhint="go"
                        >
                        <button
                            type="button"
                            class="field-icon__toggle"
                            :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                            @click="showPassword = !showPassword"
                        >
                            <AppIcon :name="showPassword ? 'eye-off' : 'eye'" :size="18" />
                        </button>
                    </div>
                </label>

                <button type="button" class="auth__forgot" @click="openExternal('/forgot-password')">
                    ¿Olvidaste tu contraseña?
                </button>

                <p v-if="shownError" class="mobile-alert" role="alert">{{ shownError }}</p>

                <AppButton type="submit" size="lg" block :loading="loading" :disabled="!loginField || !password">
                    Iniciar sesión
                </AppButton>
            </form>

            <footer class="auth__legal">
                <button type="button" @click="openExternal('/terminos')">Términos</button>
                <span>·</span>
                <button type="button" @click="openExternal('/privacidad')">Privacidad</button>
                <span>·</span>
                <span class="auth__version">v{{ APP_VERSION }}</span>
            </footer>
        </section>
    </main>
</template>

<style scoped>
.auth {
    height: 100dvh;
    min-height: 0;
    display: grid;
    grid-template-rows: minmax(8rem, 1fr) auto;
    overflow: hidden;
    background: var(--arka-bg);
}

.auth__hero {
    position: relative;
    min-height: 0;
    padding: calc(.75rem + env(safe-area-inset-top)) var(--sp-4) var(--sp-6);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    background-size: cover;
    background-position: center;
}

.auth__hero-top { display: flex; justify-content: flex-end; }

.auth__brand { display: grid; justify-items: center; gap: var(--sp-2); }
/* El logo original es oscuro; sobre la foto se usa en blanco. */
.auth__brand :deep(.mobile-brand) { filter: brightness(0) invert(1); }
.auth__brand p {
    margin: 0;
    color: rgba(255, 255, 255, .82);
    font-size: var(--fs-xs);
    font-weight: 700;
    letter-spacing: .14em;
    text-transform: uppercase;
}

/* El panel es una hoja que sube desde abajo: mismo lenguaje que el resto de la
   app, y deja los campos al alcance del pulgar en vez de centrados. */
.auth__panel {
    min-height: 0;
    max-height: 82dvh;
    padding: var(--sp-5) var(--sp-4) calc(var(--sp-3) + env(safe-area-inset-bottom));
    display: grid;
    gap: var(--sp-3);
    align-content: start;
    overflow-y: auto;
    overscroll-behavior-y: contain;
    border-radius: var(--r-2xl) var(--r-2xl) 0 0;
    background: var(--arka-card);
    box-shadow: var(--sh-4);
}

.auth__form { display: grid; gap: var(--sp-3); }
.auth__head { display: grid; gap: .3rem; }

.auth__back {
    justify-self: start;
    margin-bottom: .2rem;
    padding: .25rem .5rem .25rem 0;
    display: inline-flex;
    align-items: center;
    gap: .2rem;
    border: 0;
    background: transparent;
    color: var(--arka-primary);
    font-size: var(--fs-sm);
    font-weight: 700;
}

.auth__welcome {
    width: 2.75rem;
    height: 2.75rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

/* El prefijo de país es angosto a propósito: el número es lo que se escribe,
   el prefijo casi nunca se cambia. */
.phone-row { display: grid; grid-template-columns: 6rem minmax(0, 1fr); gap: var(--sp-2); }
.phone-row__code { padding-inline: .6rem; font-variant-numeric: tabular-nums; }

.name-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }

.field-icon { position: relative; }
.field-icon > :deep(.app-icon) {
    position: absolute;
    z-index: 1;
    top: 50%;
    left: .85rem;
    transform: translateY(-50%);
    color: var(--arka-faint);
}
.field-icon .mobile-input { padding-left: 2.6rem; }
.field-icon__toggle {
    position: absolute;
    top: 50%;
    right: .35rem;
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    transform: translateY(-50%);
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-muted);
}
.field-icon:has(.field-icon__toggle) .mobile-input { padding-right: 3rem; }

.field-help { color: var(--arka-faint); font-size: var(--fs-xs); line-height: 1.4; }
.field-error { margin: 0; color: var(--arka-danger); font-size: var(--fs-xs); font-weight: 650; }

.auth__forgot {
    justify-self: end;
    border: 0;
    padding: .2rem;
    background: transparent;
    color: var(--arka-primary);
    font-size: var(--fs-sm);
    font-weight: 650;
}

.auth__divider {
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: var(--sp-3);
    color: var(--arka-faint);
}
.auth__divider span { height: 1px; background: var(--arka-border); }
.auth__divider small { font-size: var(--fs-micro); font-weight: 700; letter-spacing: .1em; }

.google-btn {
    min-height: 3.125rem;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border-strong);
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-text);
    font-weight: 700;
}
.google-btn svg { width: 1.2rem; height: 1.2rem; }

.auth__link {
    justify-self: center;
    padding: .45rem .6rem;
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border: 0;
    background: transparent;
    color: var(--arka-primary);
    font-size: var(--fs-sm);
    font-weight: 700;
}
.auth__link:disabled { color: var(--arka-faint); }

.auth__whatsapp-link {
    margin-top: .3rem;
    padding: .55rem .75rem;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
    border: 1px solid var(--arka-primary-soft);
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    font-size: var(--fs-xs);
    font-weight: 650;
    text-align: center;
}

.auth__aside { margin: 0; text-align: center; color: var(--arka-muted); font-size: var(--fs-sm); }
.auth__aside a { color: var(--arka-primary); font-weight: 750; text-decoration: none; }

.auth__legal {
    display: flex;
    justify-content: center;
    gap: var(--sp-2);
    color: var(--arka-faint);
    font-size: var(--fs-xs);
}
.auth__legal button { border: 0; padding: .3rem; background: transparent; color: inherit; text-decoration: underline; text-underline-offset: .18rem; }
/* Sin subrayado ni color de link: es un dato para identificar el build, no
   algo que se pueda tocar. */
.auth__version { padding: .3rem; font-variant-numeric: tabular-nums; }

/* Pantallas bajas o teclado abierto: la foto se reduce a una franja y el panel
   se queda con todo el espacio útil. */
@media (max-height: 700px) {
    .auth { grid-template-rows: minmax(5.5rem, .55fr) auto; }
    .auth__hero { padding-bottom: var(--sp-4); }
    .auth__brand :deep(.mobile-brand) { height: 2.2rem; }
    .auth__panel { max-height: 88dvh; padding-top: var(--sp-4); }
}
</style>
