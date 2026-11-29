<script setup>
import { filterPhoneInput } from '../utils/phone';
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Browser } from '@capacitor/browser';
import { getCountries, register } from '../services/auth';
import { googleAuth, startGoogleSignIn } from '../services/googleAuth';
import { API_BASE_URL } from '../apiBase';
import MobileBrand from '../components/MobileBrand.vue';
import MobileThemeToggle from '../components/MobileThemeToggle.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import { notify } from '../services/feedback';
import backgroundUrl from '../assets/img/fondo-login.jpg';

// Registro completo: el camino de conductor y cooperativa, que sí necesitan
// elegir rol y una contraseña propia. Los pasajeros ya no pasan por acá —
// entran con su número y un código desde Login.vue —, así que esta pantalla
// dejó de ser la puerta principal y se ordenó alrededor de la elección de rol.
const router = useRouter();

const ROLES = [
    { value: 'conductor', label: 'Conductor', copy: 'Recibe carreras y gestiona tus clientes.', icon: 'car' },
    { value: 'cooperativa', label: 'Cooperativa', copy: 'Administra conductores y unidades.', icon: 'building' },
    { value: 'cliente', label: 'Pasajero', copy: 'Pide viajes y arma tu flota de confianza.', icon: 'user' },
];

const accountType = ref('conductor');
const firstName = ref('');
const lastName = ref('');
const email = ref('');
const countryCode = ref('+593');
const phoneLocal = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const showPassword = ref(false);

const error = ref(null);
const loading = ref(false);
const step = ref(1);

// Catálogo de países administrable desde /admin/paises (pedido explícito del
// usuario: "arka01 debe funcionar en cualquier país") — antes esta lista de
// prefijos era fija en el bundle de la app.
const countryCodes = ref(['+593']);

const chosenRole = computed(() => ROLES.find((role) => role.value === accountType.value));

const stepCopy = computed(() => [
    'Elige cómo vas a usar Arka01.',
    'Tus datos de contacto.',
    'Protege tu cuenta para terminar.',
][step.value - 1]);

const passwordLongEnough = computed(() => password.value.length >= 8);
const passwordsMatch = computed(() => Boolean(password.value) && password.value === passwordConfirmation.value);

const canAdvance = computed(() => {
    if (step.value === 1) return Boolean(accountType.value);
    if (step.value === 2) {
        return Boolean(firstName.value.trim() && lastName.value.trim() && email.value.trim() && phoneLocal.value.trim());
    }
    return passwordLongEnough.value && passwordsMatch.value;
});

function nextStep() {
    clearError();
    if (!canAdvance.value) return;
    step.value = Math.min(3, step.value + 1);
    document.querySelector('.register__panel')?.scrollTo({ top: 0, behavior: 'smooth' });
}

function previousStep() {
    clearError();
    if (step.value === 1) {
        router.push({ name: 'login' });
        return;
    }
    step.value -= 1;
}

const shownError = computed(() => error.value ?? googleAuth.error);
// Ver el equivalente en Login.vue: la vuelta de Google deja su error en el
// servicio compartido, así que un intento nuevo tiene que limpiar los dos.
const googleLoading = computed(() => googleAuth.busy);

function fail(message) {
    error.value = message;
    notify.error(message);
}

function clearError() {
    error.value = null;
    googleAuth.error = null;
}

// Abrir el navegador y procesar la vuelta viven en services/googleAuth.js —
// el retorno se escucha en la raíz (App.vue), no acá. `accountType` viaja al
// servidor para que una cuenta de Google nueva nazca con el rol que la
// persona acaba de elegir en el paso 1, en vez de quedar como pasajero.

function openExternal(path) {
    Browser.open({ url: `${API_BASE_URL}${path}` });
}

async function submit() {
    if (step.value < 3) return nextStep();
    if (!canAdvance.value) return;

    loading.value = true;
    clearError();

    try {
        const createdUser = await register({
            account_type: accountType.value,
            first_name: firstName.value,
            last_name: lastName.value,
            email: email.value,
            country_code: countryCode.value,
            phone_local: phoneLocal.value,
            password: password.value,
            password_confirmation: passwordConfirmation.value,
        });
        notify.success('Cuenta creada. ¡Bienvenido a Arka01!');
        router.replace({ name: createdUser.role === 'cooperativa' ? 'profile' : 'home' });
    } catch (e) {
        fail(e.message);
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    const countries = await getCountries();
    if (countries.length) {
        countryCodes.value = countries.map((country) => country.phone_prefix);
        countryCode.value = (countries.find((country) => country.is_default) ?? countries[0]).phone_prefix;
    }
});
</script>

<template>
    <main class="register">
        <section
            class="register__hero"
            :style="{ backgroundImage: `linear-gradient(rgba(4,28,21,.6),rgba(4,20,15,.9)),url('${backgroundUrl}')` }"
        >
            <div class="register__hero-row">
                <MobileBrand compact dark-background />
                <MobileThemeToggle />
            </div>
        </section>

        <section class="register__panel">
            <!-- Progreso: el número de paso solo, sin la barra, no dice cuánto
                 falta; la barra sola no dice en qué paso estás. Van juntos. -->
            <div class="register__progress">
                <div class="register__progress-row">
                    <span>Paso {{ step }} de 3</span>
                    <strong>{{ stepCopy }}</strong>
                </div>
                <div class="register__track"><i :style="{ width: `${(step / 3) * 100}%` }" /></div>
            </div>

            <form class="register__form" @submit.prevent="submit">
                <!-- PASO 1: rol -->
                <template v-if="step === 1">
                    <header class="register__head">
                        <h1 class="ui-title">Crear una cuenta</h1>
                        <p class="ui-dim">Si solo vas a pedir viajes, entra con tu número: es más rápido y no necesita contraseña.</p>
                    </header>

                    <RouterLink :to="{ name: 'login' }" class="fast-lane">
                        <span class="fast-lane__icon"><AppIcon name="zap" :size="18" /></span>
                        <span class="fast-lane__copy">
                            <strong>Entrar con mi número</strong>
                            <small>Un código por WhatsApp y listo</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </RouterLink>

                    <div class="register__divider"><span /><small>O ELIGE UN TIPO DE CUENTA</small><span /></div>

                    <button
                        v-for="role in ROLES"
                        :key="role.value"
                        type="button"
                        class="role"
                        :class="{ active: accountType === role.value }"
                        :aria-pressed="accountType === role.value"
                        @click="accountType = role.value"
                    >
                        <span class="role__icon"><AppIcon :name="role.icon" :size="20" /></span>
                        <span class="role__copy">
                            <strong>{{ role.label }}</strong>
                            <small>{{ role.copy }}</small>
                        </span>
                        <AppIcon :name="accountType === role.value ? 'check-circle' : 'chevron-right'" :size="20" class="role__state" />
                    </button>

                    <AppButton size="lg" block icon-right="arrow-right" @click="nextStep">
                        Continuar como {{ chosenRole.label }}
                    </AppButton>
                </template>

                <!-- PASO 2: contacto -->
                <template v-else-if="step === 2">
                    <header class="register__head">
                        <h1 class="ui-title">Tus datos</h1>
                        <p class="ui-dim">Así te identifican tus clientes y tu cooperativa.</p>
                    </header>

                    <div class="two-cols">
                        <label class="mobile-field">
                            <span>Nombre</span>
                            <input v-model="firstName" class="mobile-input" autocomplete="given-name" placeholder="Tu nombre" required>
                        </label>
                        <label class="mobile-field">
                            <span>Apellido</span>
                            <input v-model="lastName" class="mobile-input" autocomplete="family-name" placeholder="Tu apellido" required>
                        </label>
                    </div>

                    <label class="mobile-field">
                        <span>Correo electrónico</span>
                        <input
                            v-model="email"
                            class="mobile-input"
                            type="email"
                            autocomplete="email"
                            autocapitalize="none"
                            placeholder="nombre@correo.com"
                            required
                        >
                    </label>

                    <label class="mobile-field">
                        <span>Número de teléfono</span>
                        <div class="phone-row">
                            <select v-model="countryCode" class="mobile-input phone-row__code" aria-label="Código de país">
                                <option v-for="prefix in countryCodes" :key="prefix" :value="prefix">{{ prefix }}</option>
                            </select>
                            <input
                                v-model="phoneLocal"
                                class="mobile-input"
                                type="tel"
                                inputmode="numeric"
                                autocomplete="tel-national"
                                placeholder="991234567"
                                maxlength="15"
                                required
                                @input="phoneLocal = filterPhoneInput($event)"
                            >
                        </div>
                    </label>

                    <p class="register__hint">
                        <AppIcon name="shield" :size="15" />
                        Usamos este número para la seguridad de tu cuenta y los avisos de viaje.
                    </p>

                    <div class="register__actions">
                        <AppButton variant="ghost" icon="chevron-left" @click="previousStep">Atrás</AppButton>
                        <AppButton type="submit" size="lg" block :disabled="!canAdvance" icon-right="arrow-right">Continuar</AppButton>
                    </div>
                </template>

                <!-- PASO 3: contraseña -->
                <template v-else>
                    <header class="register__head">
                        <h1 class="ui-title">Protege tu cuenta</h1>
                        <p class="ui-dim">Última parte. Después entras directo.</p>
                    </header>

                    <div class="chosen">
                        <span class="chosen__icon"><AppIcon :name="chosenRole.icon" :size="18" /></span>
                        <span class="chosen__copy">
                            <small>Tipo de cuenta</small>
                            <strong>{{ chosenRole.label }}</strong>
                        </span>
                        <AppButton variant="ghost" size="sm" @click="step = 1">Cambiar</AppButton>
                    </div>

                    <label class="mobile-field">
                        <span>Contraseña</span>
                        <div class="field-icon">
                            <AppIcon name="lock" :size="18" />
                            <input
                                v-model="password"
                                class="mobile-input"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="new-password"
                                placeholder="Mínimo 8 caracteres"
                                required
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

                    <label class="mobile-field">
                        <span>Repetir contraseña</span>
                        <input
                            v-model="passwordConfirmation"
                            class="mobile-input"
                            type="password"
                            autocomplete="new-password"
                            placeholder="Escríbela de nuevo"
                            required
                        >
                    </label>

                    <!-- Requisitos como lista que se va marcando: se ve qué
                         falta antes de tocar el botón, no después del error. -->
                    <ul class="rules">
                        <li :class="{ ok: passwordLongEnough }">
                            <AppIcon :name="passwordLongEnough ? 'check-circle' : 'info'" :size="15" />
                            Al menos 8 caracteres
                        </li>
                        <li :class="{ ok: passwordsMatch }">
                            <AppIcon :name="passwordsMatch ? 'check-circle' : 'info'" :size="15" />
                            Las dos contraseñas coinciden
                        </li>
                    </ul>

                    <p v-if="shownError" class="mobile-alert" role="alert">{{ shownError }}</p>

                    <div class="register__actions">
                        <AppButton variant="ghost" icon="chevron-left" @click="previousStep">Atrás</AppButton>
                        <AppButton type="submit" size="lg" block :loading="loading" :disabled="!canAdvance">Crear mi cuenta</AppButton>
                    </div>

                    <p class="register__terms">
                        Al crear tu cuenta aceptas los
                        <button type="button" @click="openExternal('/terminos')">Términos</button> y la
                        <button type="button" @click="openExternal('/privacidad')">Política de privacidad</button>.
                    </p>
                </template>

                <p v-if="shownError && step !== 3" class="mobile-alert" role="alert">{{ shownError }}</p>

                <div v-if="step !== 3" class="register__divider"><span /><small>O</small><span /></div>

                <button v-if="step !== 3" class="google-btn" type="button" :disabled="googleLoading" @click="startGoogleSignIn(accountType)">
                    <span v-if="googleLoading" class="mobile-spinner" />
                    <svg v-else viewBox="0 0 24 24" aria-hidden="true">
                        <path fill="#4285F4" d="M21.6 12.2c0-.7-.1-1.4-.2-2H12v3.8h5.4a4.6 4.6 0 0 1-2 3v2.5h3.2c1.9-1.8 3-4.3 3-7.3Z" />
                        <path fill="#34A853" d="M12 22c2.7 0 5-.9 6.6-2.4L15.4 17c-.9.6-2 1-3.4 1a5.8 5.8 0 0 1-5.5-4H3.2v2.6A10 10 0 0 0 12 22Z" />
                        <path fill="#FBBC05" d="M6.5 14a6 6 0 0 1 0-4V7.4H3.2A10 10 0 0 0 2 12c0 1.6.4 3.2 1.2 4.6L6.5 14Z" />
                        <path fill="#EA4335" d="M12 6c1.5 0 2.8.5 3.8 1.5l2.9-2.8A9.7 9.7 0 0 0 12 2a10 10 0 0 0-8.8 5.4L6.5 10A5.8 5.8 0 0 1 12 6Z" />
                    </svg>
                    Continuar con Google
                </button>

                <p v-if="step === 1" class="register__aside">
                    ¿Ya tienes cuenta?
                    <RouterLink :to="{ name: 'login' }">Iniciar sesión</RouterLink>
                </p>
            </form>
        </section>
    </main>
</template>

<style scoped>
.register {
    height: 100dvh;
    min-height: 0;
    display: grid;
    grid-template-rows: auto minmax(0, 1fr);
    overflow: hidden;
    background: var(--arka-bg);
}

.register__hero {
    padding: calc(.7rem + env(safe-area-inset-top)) var(--sp-4) var(--sp-5);
    background-size: cover;
    background-position: center;
}

.register__hero-row { display: flex; align-items: center; justify-content: space-between; }

.register__panel {
    min-height: 0;
    margin-top: -1rem;
    padding: var(--sp-4) var(--sp-4) calc(var(--sp-6) + env(safe-area-inset-bottom));
    display: grid;
    gap: var(--sp-4);
    align-content: start;
    overflow-y: auto;
    overscroll-behavior-y: contain;
    border-radius: var(--r-2xl) var(--r-2xl) 0 0;
    background: var(--arka-card);
}

.register__progress { display: grid; gap: var(--sp-2); }
.register__progress-row { display: flex; align-items: baseline; justify-content: space-between; gap: var(--sp-3); }
.register__progress-row span { color: var(--arka-primary); font-size: var(--fs-xs); font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.register__progress-row strong { color: var(--arka-muted); font-size: var(--fs-xs); font-weight: 600; text-align: right; }

.register__track { height: .25rem; overflow: hidden; border-radius: var(--r-full); background: var(--arka-track); }
.register__track i { display: block; height: 100%; border-radius: inherit; background: var(--arka-primary); transition: width var(--t-slow) var(--ease-out); }

.register__form { display: grid; gap: var(--sp-3); }
.register__head { display: grid; gap: .3rem; }

/* Atajo al login por número: va arriba de todo porque para la mayoría de las
   personas que llegan acá es el camino correcto. */
.fast-lane {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-lg);
    background: var(--arka-primary-soft);
    color: var(--arka-text);
    text-decoration: none;
}

.fast-lane__icon,
.role__icon,
.chosen__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-primary);
}

.fast-lane__copy, .role__copy, .chosen__copy { min-width: 0; display: grid; gap: .1rem; }
.fast-lane__copy strong, .role__copy strong { font-size: var(--fs-body); font-weight: 750; }
.fast-lane__copy small, .role__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.35; }

.role {
    width: 100%;
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    text-align: left;
    transition: border-color var(--t-fast) linear, background var(--t-fast) linear;
}

.role__state { color: var(--arka-faint); }
.role.active { border-color: var(--arka-primary); background: var(--arka-primary-soft); }
.role.active .role__state { color: var(--arka-primary); }
.role.active .role__icon { background: var(--arka-primary); color: var(--arka-on-primary); }

.chosen {
    padding: var(--sp-2) var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
}
.chosen__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.chosen__copy strong { font-size: var(--fs-sm); }
.chosen__icon { background: var(--arka-primary-soft); }

.two-cols { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }
.phone-row { display: grid; grid-template-columns: 6rem minmax(0, 1fr); gap: var(--sp-2); }
.phone-row__code { padding-inline: .6rem; font-variant-numeric: tabular-nums; }

.field-icon { position: relative; }
.field-icon > :deep(.app-icon) {
    position: absolute;
    z-index: 1;
    top: 50%;
    left: .85rem;
    transform: translateY(-50%);
    color: var(--arka-faint);
}
.field-icon .mobile-input { padding-left: 2.6rem; padding-right: 3rem; }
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

.rules { margin: 0; padding: 0; display: grid; gap: .3rem; list-style: none; }
.rules li { display: flex; align-items: center; gap: .4rem; color: var(--arka-muted); font-size: var(--fs-sm); }
.rules li.ok { color: var(--arka-primary); }

.register__hint { margin: 0; display: flex; align-items: flex-start; gap: .4rem; color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.45; }
.register__hint :deep(.app-icon) { margin-top: .1rem; color: var(--arka-primary); }

.register__actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }

.register__divider { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: var(--sp-3); color: var(--arka-faint); }
.register__divider span { height: 1px; background: var(--arka-border); }
.register__divider small { font-size: var(--fs-micro); font-weight: 700; letter-spacing: .1em; }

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

.register__aside { margin: 0; text-align: center; color: var(--arka-muted); font-size: var(--fs-sm); }
.register__aside a { color: var(--arka-primary); font-weight: 750; text-decoration: none; }

.register__terms { margin: 0; color: var(--arka-faint); font-size: var(--fs-xs); line-height: 1.5; text-align: center; }
.register__terms button { border: 0; padding: 0; background: transparent; color: var(--arka-primary); font-size: inherit; font-weight: 700; text-decoration: underline; text-underline-offset: .15rem; }
</style>
