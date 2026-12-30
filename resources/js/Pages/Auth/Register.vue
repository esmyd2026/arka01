<script setup>
import { computed, ref, watch } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { buildResendCodeWhatsAppUrl } from '@/Utils/whatsapp';
import { buildCountryCodeOptions, isValidPhoneLocal as isValidPhoneLocalGeneric, maxPhoneLocalLength } from '@/Utils/countries';

const props = defineProps({
    // Pedido explícito del usuario: si el código no llega por la plantilla,
    // escribirle al bot con "No me llegó el código" abre la ventana de 24h y
    // se lo manda como texto libre — ver
    // App\Services\Chatbot\IntentActionHandlers\ResendVerificationCodeHandler.
    whatsappBusinessNumber: {
        type: String,
        default: null,
    },
    // Catálogo de países administrable desde /admin/paises (pedido
    // explícito del usuario: "arka01 debe funcionar en cualquier país") —
    // antes esta lista era fija en el código, ahora sale de
    // App\Models\Country::active(). Cada entrada trae su propio formato de
    // celular (phone_local_regex/phone_format_hint) para validar en vivo
    // sin asumir el formato de Ecuador.
    countries: {
        type: Array,
        required: true,
    },
});

const resendCodeWhatsAppUrl = computed(() => buildResendCodeWhatsAppUrl(props.whatsappBusinessNumber));

// Bug real reportado por el usuario (con capturas): en móvil, mostrar el
// nombre del país entero en el selector ya cerrado le dejaba casi nada de
// ancho al campo del número, que quedaba aplastado en una cajita minúscula
// — shortLabel (ver SearchableSelect.vue) resuelve eso sin perder el nombre
// completo en la lista desplegable, donde sí hay espacio de sobra.
const countryCodeOptions = computed(() => buildCountryCodeOptions(props.countries));

function countryFor(countryCode) {
    return props.countries.find((c) => c.phone_prefix === countryCode) ?? null;
}

// Pedido explícito del usuario: "Crear mi círculo" en Welcome.vue linkea acá
// con ?tipo=cliente — ya declaró la intención en ese botón, no hace falta
// volver a preguntarle el tipo de cuenta en el primer paso.
const preselectedAccountType = new URLSearchParams(window.location.search).get('tipo');
const validPreselection = ['cliente', 'motorizado', 'conductor', 'cooperativa', 'negocio', 'cooperativa_delivery'].includes(preselectedAccountType) ? preselectedAccountType : '';

// Reducción a 4 categorías (pedido explícito del usuario: "lo podemos
// reducir a simplemente 3... y cooperativa también... si hay una
// subsección que le pregunta ¿quiere ser cooperativa de carro o de moto?"
// — Negocio se mantiene como 4ta categoría aparte, confirmado con el
// usuario: es una cuenta organizacional que despacha a terceros, no
// alguien que "pide para sí" como un pasajero). `account_type` real
// (los 5 valores que ya entiende el backend) no cambió — solo cambió
// la UI que lleva a elegirlo: Conductor y Cooperativa abren una
// sub-pregunta antes de fijarlo.
const CATEGORY_OF_ACCOUNT_TYPE = {
    cliente: 'pasajero',
    conductor: 'conductor',
    motorizado: 'conductor',
    cooperativa: 'cooperativa',
    cooperativa_delivery: 'cooperativa',
    negocio: 'negocio',
};
const selectedCategory = ref(CATEGORY_OF_ACCOUNT_TYPE[validPreselection] ?? 'pasajero');

function chooseCategory(category) {
    selectedCategory.value = category;

    if (category === 'pasajero') form.account_type = 'cliente';
    else if (category === 'negocio') form.account_type = 'negocio';
    // Conductor/Cooperativa necesitan la sub-elección antes de fijar el
    // account_type real — "Continuar" queda deshabilitado hasta entonces
    // (ver stepIsValid: form.account_type !== '').
    else form.account_type = '';
}

function chooseSubType(accountType) {
    form.account_type = accountType;
}

// Trazabilidad de referidos (pedido explícito del usuario): quién compartió
// el enlace que trajo a esta cuenta nueva — viaja oculto en el formulario,
// nadie lo escribe a mano (ver Referral/Show.vue, RegisteredUserController::store()).
const referrerId = new URLSearchParams(window.location.search).get('ref');

// Pedido explícito del usuario ("no debemos dejar sin opción al cliente...
// debe ser dinámico"): si llegó desde el login porque no encontramos ninguna
// cuenta con ese teléfono, no lo hace escribirlo de nuevo — Auth/Login.vue
// manda el mismo número por acá (ver registerLink allá). Se sanea al vuelo
// con el mismo criterio que sanitizePhoneLocal() de más abajo (sin el "593"
// del código de país ni el 0 inicial), para que ya quede listo tal cual lo
// esperaría escribir a mano.
const prefilledPhoneParam = new URLSearchParams(window.location.search).get('telefono');
let prefilledPhoneLocal = '';
if (prefilledPhoneParam) {
    let digits = prefilledPhoneParam.replace(/\D/g, '');
    if (digits.startsWith('593') && digits.length > 9) digits = digits.slice(3);
    prefilledPhoneLocal = digits;
}

const form = useForm({
    // En la primera visita se propone Pasajero, como en el diseño aprobado;
    // la persona todavía puede cambiarlo antes de continuar.
    account_type: validPreselection || 'cliente',
    first_name: '',
    last_name: '',
    email: '',
    country_code: (props.countries.find((c) => c.is_default) ?? props.countries[0])?.phone_prefix ?? '',
    phone_local: prefilledPhoneLocal,
    password: '',
    password_confirmation: '',
    ref: referrerId || null,
    lat: null,
    lng: null,
});

// Pedido explícito del usuario: "ver de dónde se registran las personas,
// por su ubicación" — se pide apenas se abre la pantalla, en silencio, para
// que ya esté lista para cuando mande el formulario en el último paso (no
// es un paso más del asistente, no agrega fricción). Si el navegador la
// niega, no la soporta, o tarda demasiado, el registro sigue igual — nunca
// bloquea nada (ver RegisteredUserController::store()).
if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(
        (position) => {
            form.lat = position.coords.latitude;
            form.lng = position.coords.longitude;
        },
        () => {
            // Denegada, no disponible, o timeout — no pasa nada, se registra igual.
        },
        { timeout: 8000, maximumAge: 300000 }
    );
}

// Pedido explícito del usuario ("la gente se pierde" entre iniciar sesión y
// crear cuenta): si el correo o el teléfono ya tienen cuenta (mensajes
// puntuales de RegisteredUserController::store()), se ofrece el atajo a
// iniciar sesión en vez de dejar a la persona en un callejón sin salida.
const showsAccountExistsError = computed(
    () =>
        (form.errors.email ?? '').includes('¿Ya tiene una cuenta?') ||
        (form.errors.phone_local ?? '').includes('¿Ya tiene una cuenta?')
);

// Registro guiado paso a paso (consideración agregada al alcance: el usuario
// pidió explícitamente que no sea un formulario largo de una sola vez, sino
// que vaya "registrando poco a poco" con feedback de progreso) — un dato por
// pantalla, empezando por el tipo de cuenta porque cambia a dónde va apenas
// termina (ver RegisteredUserController::store()).
//
// Registro rápido (pedido explícito del usuario, "que simplemente sea con
// el numero de telefono"): SOLO para cliente — conductor/cooperativa siguen
// el registro largo de siempre, sin tocarlo, porque necesitan datos que el
// teléfono solo no cubre (ver QuickRegistrationController).
const isQuickSignup = computed(() => form.account_type === 'cliente' || form.account_type === 'motorizado');
const STEPS = computed(() => (isQuickSignup.value ? ['account_type', 'phone', 'code'] : ['account_type', 'name', 'email', 'phone', 'password']));
const currentStep = ref(validPreselection ? 1 : 0);

// Mismo ícono de "ojito" que ya usa Auth/Login.vue (pedido explícito del
// usuario) — un solo toggle para las dos contraseñas, no tiene sentido
// mostrar una sí y la otra no cuando lo que se está comparando es que
// coincidan.
const showPassword = ref(false);
const isLastStep = computed(() => currentStep.value === STEPS.value.length - 1);

// Feedback en vivo de qué le falta a la contraseña (más intuitivo que
// enterarse recién al mandar el formulario) — mismas reglas que el backend
// (Rules\Password::defaults()->min(8)->mixedCase()->numbers()).
const passwordChecks = computed(() => ({
    length: form.password.length >= 8,
    mixedCase: /[a-z]/.test(form.password) && /[A-Z]/.test(form.password),
    number: /\d/.test(form.password),
}));

// Mismo criterio que App\Rules\ValidPhoneNumberLocal (backend): para Ecuador
// un celular real tiene 9 dígitos y empieza en 9 (sin el 0 inicial, que ya
// lo reemplaza el código de país), y se descartan números "de relleno"
// obvios como 999999999. Pedido explícito del usuario, con ejemplos reales
// que antes pasaban el formato viejo sin ser un celular de verdad.
function isValidPhoneLocal(value, countryCode) {
    return isValidPhoneLocalGeneric(value, countryFor(countryCode));
}

// Bug real reportado por el usuario (con captura: el campo dejaba escribir
// más de 20 dígitos aunque un celular ecuatoriano son 9): antes solo se
// invalidaba el paso al mandar el formulario, nada impedía seguir tecleando
// de más. Ahora se sanea en cada tecla — saca todo lo que no sea dígito, el
// 0 inicial si el país lo antepone (strips_leading_zero) y corta al máximo
// real de ese país (derivado de su phone_local_regex, ver Utils/countries.js).
const phoneMaxLength = computed(() => maxPhoneLocalLength(countryFor(form.country_code)));

function sanitizePhoneLocal() {
    let digits = form.phone_local.replace(/\D/g, '');
    if (countryFor(form.country_code)?.strips_leading_zero) digits = digits.replace(/^0+/, '');
    form.phone_local = digits.slice(0, phoneMaxLength.value);
}

// Si cambia de país con un número ya escrito (ej. de +593 a +51), lo vuelve
// a sanear contra el nuevo máximo — un número de 10 dígitos de otro país no
// debería quedar cortado en 9 solo porque antes tenía elegido Ecuador.
watch(() => form.country_code, sanitizePhoneLocal);

// Termina de limpiar el precargado desde ?telefono= (ver prefilledPhoneLocal
// arriba) — mismo criterio que cualquier otro número: sin el 0 inicial ni
// más dígitos de los que corresponden.
if (prefilledPhoneLocal) sanitizePhoneLocal();

// Validación mínima del lado del cliente para habilitar "Siguiente" — la
// validación real (unicidad de correo/teléfono, reglas completas) sigue
// siendo del backend al mandar el formulario en el último paso.
const stepIsValid = computed(() => {
    switch (STEPS.value[currentStep.value]) {
        case 'account_type':
            return form.account_type !== '';
        case 'name':
            return form.first_name.trim().length > 0 && form.last_name.trim().length > 0;
        case 'email':
            return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email);
        case 'phone':
            return isValidPhoneLocal(form.phone_local, form.country_code);
        case 'code':
            return showPasswordFallback.value
                ? fallbackPasswordChecks.value.length && fallbackPasswordChecks.value.mixedCase && fallbackPasswordChecks.value.number
                    && fallbackPasswordForm.password === fallbackPasswordForm.password_confirmation
                : quickCodeForm.code.length === 6;
        case 'password':
            return passwordChecks.value.length && passwordChecks.value.mixedCase && passwordChecks.value.number
                && form.password === form.password_confirmation;
        default:
            return true;
    }
});

// Mensaje de aliento según cuánto falta (pedido explícito del usuario: "que
// vaya diciendo ya casi terminamos").
const progressPercent = computed(() => Math.round(((currentStep.value + 1) / STEPS.value.length) * 100));
const accountTypeLabel = computed(() => ({
    cliente: 'pasajero',
    conductor: 'conductor',
    cooperativa: 'cooperativa',
    negocio: 'negocio',
    cooperativa_delivery: 'cooperativa',
}[form.account_type] || 'continuar'));
const encouragement = computed(() => {
    if (isLastStep.value) return '¡Ya casi terminamos! Un último paso.';
    if (currentStep.value === 0) return 'Empecemos por lo básico.';
    if (progressPercent.value >= 60) return 'Vas muy bien, seguí así.';
    return `Paso ${currentStep.value + 1} de ${STEPS.value.length}.`;
});

// Registro rápido (ver isQuickSignup arriba): teléfono -> código -> (ya
// logueado) completar nombre. sendCode() es JSON (se queda en esta misma
// pantalla, solo avanza de paso) — verifyCode() sí navega de verdad (loguea
// y redirige a completar el perfil), por eso ese paso usa un form de Inertia
// aparte en vez de axios (ver App\Http\Controllers\Auth\QuickRegistrationController).
const quickCodeForm = useForm({ phone: '', code: '' });
const quickSending = ref(false);
// Qué canal mandó el código de verdad (pedido explícito del usuario:
// "priorizar el teléfono pero si no que sea por email") — solo cambia el
// mensaje que se muestra, el botón de "no me llegó" sigue disponible sin
// importar esto: un envío "exitoso" igual puede no llegar nunca de verdad.
const quickSentVia = ref(null);
// Verificación de respaldo (pedido explícito del usuario: sin proveedor de
// WhatsApp/SMS conectado todavía, un admin la activa desde
// /admin/integraciones/login-por-codigo para no bloquear el registro) — el
// código sigue siendo aleatorio, solo se muestra acá en vez de llegar por
// un canal real.
const quickDebugCode = ref(null);

async function requestQuickCode({ advance }) {
    quickSending.value = true;
    form.clearErrors('phone_local', 'country_code', 'email');
    quickCodeForm.clearErrors('code');

    try {
        const { data } = await window.axios.post(route('quick-registration.send-code'), {
            country_code: form.country_code,
            phone_local: form.phone_local,
            email: form.email || null,
            account_type: form.account_type,
        });

        quickCodeForm.phone = form.country_code + form.phone_local;
        quickSentVia.value = data.sent_via;
        quickDebugCode.value = data.debug_code ?? null;
        if (quickDebugCode.value) quickCodeForm.code = quickDebugCode.value;

        if (advance) currentStep.value++;
    } catch (error) {
        const errors = error.response?.data?.errors ?? {};
        const fields = Object.keys(errors);
        if (fields.length) {
            fields.forEach((field) => form.setError(field, errors[field][0]));
            // Un error de teléfono/correo solo se ve en el paso 'phone' — si
            // esto pasó reenviando desde el paso 'code', hay que volver a mostrarlo.
            if (!advance) currentStep.value--;
        } else {
            // Sin campo puntual (ej. WhatsApp caído a nivel de red): el
            // mensaje tiene que verse en el paso donde está la persona ahora.
            (advance ? form : quickCodeForm).setError(advance ? 'phone_local' : 'code', 'No pudimos enviar el código — intente de nuevo en un rato.');
        }
    } finally {
        quickSending.value = false;
    }
}

const sendQuickCode = () => requestQuickCode({ advance: true });
const resendQuickCode = () => requestQuickCode({ advance: false });

function submitQuickCode() {
    quickCodeForm.post(route('quick-registration.verify'));
}

// Escape final (pedido explícito del usuario: "que le diga un botón no me
// llegó el mensaje y que lo deje pasar igual pero que le pida una
// contraseña") — reemplaza el código por una contraseña elegida ahí mismo,
// en vez de dejarlo esperando un mensaje que puede no llegar nunca.
const showPasswordFallback = ref(false);
const fallbackPasswordForm = useForm({ phone: '', password: '', password_confirmation: '' });
const fallbackPasswordChecks = computed(() => ({
    length: fallbackPasswordForm.password.length >= 8,
    mixedCase: /[a-z]/.test(fallbackPasswordForm.password) && /[A-Z]/.test(fallbackPasswordForm.password),
    number: /\d/.test(fallbackPasswordForm.password),
}));

function openPasswordFallback() {
    fallbackPasswordForm.phone = quickCodeForm.phone;
    showPasswordFallback.value = true;
}

function submitPasswordFallback() {
    fallbackPasswordForm.post(route('quick-registration.finish-without-code'), {
        onFinish: () => fallbackPasswordForm.reset('password', 'password_confirmation'),
    });
}

function goNext() {
    if (!stepIsValid.value) return;

    const stepName = STEPS.value[currentStep.value];

    if (isQuickSignup.value && stepName === 'phone') {
        sendQuickCode();
        return;
    }

    if (isQuickSignup.value && stepName === 'code') {
        if (showPasswordFallback.value) {
            submitPasswordFallback();
        } else {
            submitQuickCode();
        }
        return;
    }

    if (isLastStep.value) {
        submit();
        return;
    }
    currentStep.value++;
}

function goBack() {
    if (currentStep.value > 0) currentStep.value--;
}

// Si el backend rechaza algo (ej. correo ya registrado, solo se sabe al
// mandar el formulario), hay que llevar al usuario de vuelta al paso donde
// está ese campo — si no, el error queda invisible detrás de una pantalla
// que ya no muestra ese input.
const FIELD_STEP = {
    account_type: 0,
    name: 1, // compatibilidad con una respuesta de backend anterior
    first_name: 1,
    last_name: 1,
    email: 2,
    country_code: 3,
    phone_local: 3,
    password: 4,
    password_confirmation: 4,
};

const submit = () => {
    form.post(route('register'), {
        onError: (errors) => {
            const erroredFields = Object.keys(errors);
            const steps = erroredFields.map((field) => FIELD_STEP[field] ?? STEPS.value.length - 1);
            if (steps.length) currentStep.value = Math.min(...steps);
        },
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <GuestLayout registration-showcase max-width-class="sm:max-w-lg">
        <Head title="Crear cuenta" />

        <!-- Progreso: barra + mensaje de aliento (pedido explícito del usuario). -->
        <div class="register-progress mb-6">
            <div class="flex items-center justify-between text-xs text-arka-text-muted mb-1.5">
                <span>Paso {{ currentStep + 1 }} de {{ STEPS.length }}</span>
                <span>{{ progressPercent }}%</span>
            </div>
            <div class="h-1.5 w-full rounded-full bg-arka-text-muted/15 overflow-hidden">
                <div
                    class="h-full bg-arka-primary transition-all duration-300"
                    :style="{ width: `${progressPercent}%` }"
                />
            </div>
            <p v-if="currentStep > 0" class="mt-2 text-sm text-arka-primary-bright font-medium">{{ encouragement }}</p>
        </div>

        <form @submit.prevent="goNext">
            <!-- Paso 1: tipo de cuenta (pedido explícito del usuario: elegir esto
                 primero, antes que cualquier otro dato). -->
            <div v-if="STEPS[currentStep] === 'account_type'">
                <div class="register-heading">
                    <h1>Crea tu cuenta</h1>
                    <p>Solo te tomará unos minutos.</p>
                </div>

                <InputLabel class="register-question" value="¿Cómo quieres usar Arka01?" />
                <div class="register-account-options mt-3 grid grid-cols-1 gap-3">
                    <!-- Pasajero: pedir un viaje o un envío, directo o vía
                         cooperativa, queda todo dentro de esta misma cuenta
                         (sin sub-pregunta acá — la elección de cómo pedir
                         cada cosa es del flujo de pedir, no del registro). -->
                    <button
                        type="button"
                        class="register-account-option p-4 rounded-arka border-2 text-start transition"
                        :class="selectedCategory === 'pasajero' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                        @click="chooseCategory('pasajero')"
                    >
                        <span class="register-account-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="3.5"/><path stroke-linecap="round" d="M4.5 20a7.5 7.5 0 0 1 15 0"/></svg></span>
                        <span class="register-account-copy"><strong>Pasajero</strong><small>Pide un viaje o un envío, directo o por tu cooperativa.</small></span>
                        <span v-if="selectedCategory === 'pasajero'" class="register-account-check">✓</span>
                        <svg class="register-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7"/></svg>
                    </button>

                    <!-- Conductor: agrupa lo que antes eran dos tarjetas
                         separadas (Conductor/Motorizado) — la sub-pregunta de
                         abajo decide cuál `account_type` real se manda
                         (conductor sigue el registro largo, motorizado el
                         rápido — ver isQuickSignup). -->
                    <button
                        type="button"
                        class="register-account-option p-4 rounded-arka border-2 text-start transition"
                        :class="selectedCategory === 'conductor' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                        @click="chooseCategory('conductor')"
                    >
                        <span class="register-account-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l2.5-6.5A2 2 0 0 1 8.35 8.2h7.3a2 2 0 0 1 1.85 1.3L20 16M4 16h16v3H4v-3Z"/></svg></span>
                        <span class="register-account-copy"><strong>Conductor</strong><small>Recibe carreras de pasajeros o entregas de motorizado.</small></span>
                        <span v-if="selectedCategory === 'conductor'" class="register-account-check">✓</span>
                        <svg class="register-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7"/></svg>
                    </button>

                    <!-- Sub-pregunta de Conductor: ¿de pasajeros o de
                         delivery? Solo visible mientras no se eligió
                         ninguna variante todavía (form.account_type queda
                         vacío hasta entonces, ver chooseCategory()). -->
                    <div v-if="selectedCategory === 'conductor'" class="register-subtype-options grid grid-cols-2 gap-2 -mt-1 ms-2">
                        <button
                            type="button"
                            class="register-subtype-option p-3 rounded-arka border-2 text-start transition"
                            :class="form.account_type === 'conductor' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                            @click="chooseSubType('conductor')"
                        >
                            <strong>De pasajeros</strong>
                            <small>Gestiona tus clientes y recibe carreras.</small>
                        </button>
                        <button
                            type="button"
                            class="register-subtype-option p-3 rounded-arka border-2 text-start transition"
                            :class="form.account_type === 'motorizado' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                            @click="chooseSubType('motorizado')"
                        >
                            <strong>Motorizado (delivery)</strong>
                            <small>Haz entregas para negocios y gana por cada envío.</small>
                        </button>
                    </div>

                    <!-- Cooperativa: agrupa Cooperativa (pasajeros) y
                         Cooperativa de motorizados. -->
                    <button
                        type="button"
                        class="register-account-option p-4 rounded-arka border-2 text-start transition"
                        :class="selectedCategory === 'cooperativa' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                        @click="chooseCategory('cooperativa')"
                    >
                        <span class="register-account-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 21h18M5 21V8l7-4 7 4v13M9 12h6m-6 4h6"/></svg></span>
                        <span class="register-account-copy"><strong>Cooperativa</strong><small>Administra tus conductores o tus motorizados.</small></span>
                        <span v-if="selectedCategory === 'cooperativa'" class="register-account-check">✓</span>
                        <svg class="register-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7"/></svg>
                    </button>

                    <!-- Sub-pregunta de Cooperativa: ¿de carro o de moto? -->
                    <div v-if="selectedCategory === 'cooperativa'" class="register-subtype-options grid grid-cols-2 gap-2 -mt-1 ms-2">
                        <button
                            type="button"
                            class="register-subtype-option p-3 rounded-arka border-2 text-start transition"
                            :class="form.account_type === 'cooperativa' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                            @click="chooseSubType('cooperativa')"
                        >
                            <strong>De carro</strong>
                            <small>Registra tu cooperativa y administra tus conductores.</small>
                        </button>
                        <button
                            type="button"
                            class="register-subtype-option p-3 rounded-arka border-2 text-start transition"
                            :class="form.account_type === 'cooperativa_delivery' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                            @click="chooseSubType('cooperativa_delivery')"
                        >
                            <strong>De moto</strong>
                            <small>Registra tu cooperativa y administra tus couriers.</small>
                        </button>
                    </div>

                    <!-- Negocio (vertical Delivery): se mantiene aparte —
                         decisión confirmada con el usuario, no es alguien
                         que "pide para sí" como un pasajero, es una cuenta
                         organizacional que despacha a terceros. -->
                    <button
                        type="button"
                        class="register-account-option p-4 rounded-arka border-2 text-start transition"
                        :class="selectedCategory === 'negocio' ? 'border-arka-primary bg-arka-primary/10' : 'border-arka-border hover:border-arka-text-muted/40'"
                        @click="chooseCategory('negocio')"
                    >
                        <span class="register-account-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 9.5 12 4l9 5.5M5 10v10h14V10M9 20v-6h6v6"/></svg></span>
                        <span class="register-account-copy"><strong>Negocio</strong><small>Gestiona entregas con motorizados de confianza.</small></span>
                        <span v-if="selectedCategory === 'negocio'" class="register-account-check">✓</span>
                        <svg class="register-account-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7"/></svg>
                    </button>
                </div>
                <!-- Transparencia (pedido explícito del usuario: pedir la
                     ubicación al registrarse) — el navegador va a mostrar su
                     propio permiso nativo de todas formas; esto solo explica
                     para qué, sin ocupar espacio de por sí (pedido explícito
                     del usuario: "ocultá esto o dejalo como más
                     información") — colapsado por defecto. -->
                <details class="mt-3 text-xs text-arka-text-muted">
                    <summary class="cursor-pointer select-none hover:text-arka-text">📍 ¿Por qué nos pide la ubicación?</summary>
                    <p class="mt-1">
                        Es posible que el navegador le pida acceso a su ubicación — nos ayuda a completar su ciudad
                        automáticamente. Si prefiere no compartirla, puede seguir igual.
                    </p>
                </details>
                <InputError class="mt-2" :message="form.errors.account_type" />
            </div>

            <!-- Paso 2: nombres separados para evitar que el sistema tenga
                 que adivinar cuál parte corresponde al apellido. En la base
                 se conserva `users.name` como nombre completo para mantener
                 compatibilidad con todos los perfiles actuales. -->
            <div v-else-if="STEPS[currentStep] === 'name'">
                <p class="mb-3 text-sm font-medium text-arka-text">¿Cuál es tu Nombre?</p>
                <!-- Pedido explícito del usuario: alguien que acaba de elegir
                     "Cooperativa"/"Negocio" en el paso anterior puede pensar
                     que acá va el nombre de la organización — este paso es
                     SIEMPRE la persona dueña de la cuenta; el nombre
                     comercial se completa después, en su propio perfil (ver
                     Cooperative/Profile.vue, "Nombre comercial"). -->
                <p
                    v-if="selectedCategory === 'cooperativa' || selectedCategory === 'negocio'"
                    class="-mt-2 mb-3 text-xs text-arka-text-muted"
                >
                    No coloques el nombre {{ selectedCategory === 'cooperativa' ? 'de la cooperativa' : 'del negocio' }}, sino tu nombre — eso lo completás después, en su perfil.
                </p>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel for="first_name" value="Nombre" />
                        <TextInput
                            id="first_name"
                            v-model="form.first_name"
                            type="text"
                            class="mt-1 block w-full"
                            required
                            autofocus
                            autocomplete="given-name"
                        />
                        <InputError class="mt-2" :message="form.errors.first_name" />
                    </div>
                    <div>
                        <InputLabel for="last_name" value="Apellido" />
                        <TextInput
                            id="last_name"
                            v-model="form.last_name"
                            type="text"
                            class="mt-1 block w-full"
                            required
                            autocomplete="family-name"
                            @keydown.enter.prevent="goNext"
                        />
                        <InputError class="mt-2" :message="form.errors.last_name" />
                    </div>
                </div>
                <InputError class="mt-2" :message="form.errors.name" />
            </div>

            <!-- Paso 3: correo -->
            <div v-else-if="STEPS[currentStep] === 'email'">
                <InputLabel for="email" value="¿Cuál es su correo electrónico?" />
                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                    @keydown.enter.prevent="goNext"
                />
                <InputError class="mt-2" :message="form.errors.email" />

                <!-- Pedido explícito del usuario ("la gente se pierde"): si
                     ese correo ya tiene cuenta, ofrecer iniciar sesión en vez
                     de dejarlo sin salida. -->
                <p v-if="showsAccountExistsError" class="mt-2 text-sm">
                    <Link :href="route('login')" class="text-arka-primary hover:text-arka-primary-bright font-medium">
                        Iniciar sesión →
                    </Link>
                </p>
            </div>

            <!-- Paso 4: teléfono -->
            <div v-else-if="STEPS[currentStep] === 'phone'">
                <!-- El teléfono es obligatorio: es lo que permite que otros usuarios
                     te encuentren para invitarte a su flota (sección 3.2 del alcance).
                     Se verifica por WhatsApp después de crear la cuenta (consideración
                     de seguridad agregada al alcance), por eso pedimos el código de
                     país por separado — hace falta el número completo en formato
                     internacional para poder mandar el mensaje. -->
                <InputLabel for="phone_local" value="¿Cuál es su número de teléfono?" />

                <!-- Registro rápido (pedido explícito del usuario): acá no se pide
                     nada más — le mandamos un código por WhatsApp y con eso alcanza. -->
                <p v-if="isQuickSignup" class="mt-1 text-xs text-arka-text-muted">
                   <!--  Le vamos a enviar un código de un solo uso por WhatsApp para confirmarlo. -->
                </p>

                <!-- Bug real reportado por el usuario (con capturas): en móvil, el
                     selector de país con el nombre completo le quitaba casi todo
                     el ancho al campo del número, que quedaba aplastado en una
                     cajita minúscula — shrink-0 + w-28 lo mantiene angosto y
                     fijo, min-w-0 en el input deja que sí se achique el select
                     (no el número) si hiciera falta. -->
                <div class="mt-1 flex gap-2">
                    <SearchableSelect
                        id="country_code"
                        class="w-28 shrink-0"
                        v-model="form.country_code"
                        :options="countryCodeOptions"
                    />

                    <TextInput
                        id="phone_local"
                        type="tel"
                        class="block w-full min-w-0 flex-1"
                        v-model="form.phone_local"
                        required
                        autofocus
                        autocomplete="tel-national"
                        placeholder="991234567"
                        :maxlength="phoneMaxLength"
                        @input="sanitizePhoneLocal"
                        @keydown.enter.prevent="goNext"
                    />
                </div>
                <!-- Pedido explícito del usuario: validar que sea un celular
                     real del país elegido y no cualquier cadena — ver
                     App\Rules\ValidPhoneNumberLocal (backend) e
                     isValidPhoneLocal() acá arriba (mismo criterio, en vivo).
                     El texto de ayuda sale de phone_format_hint del país
                     (administrable en /admin/paises), no queda fijo para
                     Ecuador como antes. -->
                <p class="mt-1 text-xs text-arka-text-muted">
                    <template v-if="countryFor(form.country_code)?.phone_format_hint">{{ countryFor(form.country_code).phone_format_hint }} — sin espacios ni guiones.</template>
                    <template v-else>Sin el 0 inicial ni espacios — solo los dígitos.</template>
                </p>

                <InputError class="mt-2" :message="form.errors.country_code" />
                <InputError class="mt-1" :message="form.errors.phone_local" />

                <!-- Pedido explícito del usuario ("la gente se pierde"): si
                     ese teléfono ya tiene cuenta, ofrecer iniciar sesión en
                     vez de dejarlo sin salida. -->
                <p v-if="showsAccountExistsError" class="mt-2 text-sm">
                    <Link :href="route('login')" class="text-arka-primary hover:text-arka-primary-bright font-medium">
                        Iniciar sesión →
                    </Link>
                </p>

                <!-- Pedido explícito del usuario ("priorizar el teléfono
                     pero si no que sea por email"): opcional, solo como
                     respaldo si el código por WhatsApp no llega. -->
                <div v-if="isQuickSignup" class="mt-4">
                    <InputLabel for="quick_email" value="Correo (opcional)" />
                    <TextInput
                        id="quick_email"
                        type="email"
                        class="mt-1 block w-full"
                        v-model="form.email"
                        autocomplete="email"
                        placeholder="El email es opcional"
                        @keydown.enter.prevent="goNext"
                    />
                    <InputError class="mt-2" :message="form.errors.email" />
                </div>
            </div>

            <!-- Paso de código (solo registro rápido, pedido explícito del
                 usuario): el número ya quedó guardado en sendQuickCode(), acá
                 solo falta confirmar el código. -->
            <div v-else-if="STEPS[currentStep] === 'code' && !showPasswordFallback">
                <InputLabel for="quick_code" :value="quickSentVia === 'email' ? 'Escriba el código que le llegó por correo' : 'Escriba el código que le llegó por WhatsApp'" />
                <p class="mt-1 text-xs text-arka-text-muted">
                    <template v-if="quickDebugCode">Verificación de respaldo activa: su código es <strong>{{ quickDebugCode }}</strong>.</template>
                    <template v-else-if="quickSentVia === 'email'">No pudimos mandarlo por WhatsApp — se lo enviamos a su correo.</template>
                    <template v-else-if="quickSentVia === 'whatsapp'">Lo enviamos al {{ quickCodeForm.phone }}.</template>
                    <template v-else>No pudimos enviarlo ni por WhatsApp ni por correo — puede intentar de nuevo o continuar con una contraseña.</template>
                </p>

                <TextInput
                    id="quick_code"
                    type="text"
                    inputmode="numeric"
                    maxlength="6"
                    class="mt-2 block w-full tracking-[0.3em] text-center text-lg"
                    v-model="quickCodeForm.code"
                    required
                    autofocus
                    placeholder="000000"
                    @keydown.enter.prevent="goNext"
                />
                <InputError class="mt-2" :message="quickCodeForm.errors.code" />

                <!-- Pedido explícito del usuario: "usariamos las dos manera,
                     principalmente la de la plantilla, pero si no funciona...
                     que lo mande al whatsapp al bot con ese mensaje 'no me
                     llego el codigo' y desde allí validemos y le mandemos el
                     codigo" — escribirle al bot abre la ventana de 24h, así
                     que ahí el código se manda como texto libre, sin
                     depender de la plantilla que puede estar fallando (ver
                     ResendVerificationCodeHandler). -->
                <a
                    v-if="resendCodeWhatsAppUrl"
                    :href="resendCodeWhatsAppUrl"
                    target="_blank"
                    rel="noopener"
                    class="mt-3 flex items-center justify-center gap-2 rounded-arka border border-arka-primary/30 bg-arka-primary/10 px-3 py-2.5 text-sm font-medium text-arka-primary-bright hover:bg-arka-primary/15"
                >
                    Escribirle al WhatsApp de Arka01: "No me llegó el código" →
                </a>

                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1">
                    <button
                        type="button"
                        class="text-xs text-arka-primary hover:text-arka-primary-bright underline disabled:opacity-50"
                        :disabled="quickSending"
                        @click="resendQuickCode"
                    >
                        {{ quickSending ? 'Enviando…' : 'Reenviar código' }}
                    </button>

                    <!-- Pedido explícito del usuario: "que le diga un botón
                         no me llegó el mensaje y que lo deje pasar igual
                         pero que le pida una contraseña" — visible siempre,
                         un envío "exitoso" igual puede no llegar nunca. -->
                    <button
                        type="button"
                        class="text-xs text-arka-text-muted hover:text-arka-text underline"
                        @click="openPasswordFallback"
                    >
                        No me llegó ningún código
                    </button>
                </div>
            </div>

            <!-- Escape final (ver openPasswordFallback()): en vez de seguir
                 esperando un código, elige una contraseña ahí mismo. -->
            <div v-else-if="STEPS[currentStep] === 'code' && showPasswordFallback">
                <InputLabel value="Elija una contraseña para continuar" />
                <p class="mt-1 text-xs text-arka-text-muted">
                    No pudimos confirmarle el teléfono por ahora — con esta contraseña puede entrar igual, y puede verificarlo más tarde desde su perfil.
                </p>

                <div class="relative mt-3">
                    <TextInput
                        :type="showPassword ? 'text' : 'password'"
                        class="block w-full pr-10"
                        v-model="fallbackPasswordForm.password"
                        required
                        autofocus
                        autocomplete="new-password"
                    />
                    <button
                        type="button"
                        class="absolute inset-y-0 right-0 flex items-center px-3 text-arka-text-muted hover:text-arka-text focus:outline-none"
                        :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                        tabindex="-1"
                        @click="showPassword = !showPassword"
                    >
                        <svg v-if="showPassword" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.58 10.58a2 2 0 0 0 2.83 2.83M9.88 4.24A9.53 9.53 0 0 1 12 4c5 0 9 4 10 8-.32 1.13-.88 2.24-1.62 3.24M6.53 6.53C4.6 7.83 3.15 9.71 2 12c1 4 5 8 10 8 1.35 0 2.63-.28 3.78-.79" />
                        </svg>
                        <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2 12s4-8 10-8 10 8 10 8-4 8-10 8-10-8-10-8Z" />
                            <circle cx="12" cy="12" r="3" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </button>
                </div>

                <ul v-if="fallbackPasswordForm.password.length" class="mt-2 space-y-1 text-xs">
                    <li :class="fallbackPasswordChecks.length ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ fallbackPasswordChecks.length ? '✓' : '·' }} Al menos 8 caracteres
                    </li>
                    <li :class="fallbackPasswordChecks.mixedCase ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ fallbackPasswordChecks.mixedCase ? '✓' : '·' }} Mayúsculas y minúsculas
                    </li>
                    <li :class="fallbackPasswordChecks.number ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ fallbackPasswordChecks.number ? '✓' : '·' }} Al menos un número
                    </li>
                </ul>
                <InputError class="mt-2" :message="fallbackPasswordForm.errors.password" />

                <div class="mt-3">
                    <InputLabel value="Confirme la contraseña" />
                    <TextInput
                        :type="showPassword ? 'text' : 'password'"
                        class="mt-1 block w-full"
                        v-model="fallbackPasswordForm.password_confirmation"
                        required
                        autocomplete="new-password"
                        @keydown.enter.prevent="goNext"
                    />
                    <InputError class="mt-2" :message="fallbackPasswordForm.errors.password_confirmation" />
                </div>

                <button
                    type="button"
                    class="mt-3 text-xs text-arka-primary hover:text-arka-primary-bright underline"
                    @click="showPasswordFallback = false"
                >
                    ← Prefiero intentar con el código de nuevo
                </button>
            </div>

            <!-- Paso 5: contraseña -->
            <div v-else-if="STEPS[currentStep] === 'password'">
                <InputLabel for="password" value="Elegí una contraseña" />

                <div class="relative mt-1">
                    <TextInput
                        id="password"
                        :type="showPassword ? 'text' : 'password'"
                        class="block w-full pr-10"
                        v-model="form.password"
                        required
                        autofocus
                        autocomplete="new-password"
                    />
                    <button
                        type="button"
                        class="absolute inset-y-0 right-0 flex items-center px-3 text-arka-text-muted hover:text-arka-text focus:outline-none"
                        :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                        tabindex="-1"
                        @click="showPassword = !showPassword"
                    >
                        <svg v-if="showPassword" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.58 10.58a2 2 0 0 0 2.83 2.83M9.88 4.24A9.53 9.53 0 0 1 12 4c5 0 9 4 10 8-.32 1.13-.88 2.24-1.62 3.24M6.53 6.53C4.6 7.83 3.15 9.71 2 12c1 4 5 8 10 8 1.35 0 2.63-.28 3.78-.79" />
                        </svg>
                        <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2 12s4-8 10-8 10 8 10 8-4 8-10 8-10-8-10-8Z" />
                            <circle cx="12" cy="12" r="3" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </button>
                </div>

                <!-- Feedback en vivo (más intuitivo que un solo mensaje de error
                     genérico recién al mandar el formulario). -->
                <ul v-if="form.password.length" class="mt-2 space-y-1 text-xs">
                    <li :class="passwordChecks.length ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ passwordChecks.length ? '✓' : '·' }} Al menos 8 caracteres
                    </li>
                    <li :class="passwordChecks.mixedCase ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ passwordChecks.mixedCase ? '✓' : '·' }} Mayúsculas y minúsculas
                    </li>
                    <li :class="passwordChecks.number ? 'text-arka-primary-bright' : 'text-arka-text-muted'">
                        {{ passwordChecks.number ? '✓' : '·' }} Al menos un número
                    </li>
                </ul>

                <InputError class="mt-2" :message="form.errors.password" />

                <div class="mt-4">
                    <InputLabel for="password_confirmation" value="Confirmá la contraseña" />
                    <TextInput
                        id="password_confirmation"
                        :type="showPassword ? 'text' : 'password'"
                        class="mt-1 block w-full"
                        v-model="form.password_confirmation"
                        required
                        autocomplete="new-password"
                        @keydown.enter.prevent="goNext"
                    />
                    <InputError class="mt-2" :message="form.errors.password_confirmation" />
                </div>

                <!-- Bug real reportado por el usuario: un registro por link de
                     referido con un `ref` inválido fallaba la validación del
                     backend, pero como este campo no tenía ningún InputError
                     en ningún paso, la persona quedaba trabada acá sin ver
                     nunca por qué — solo parecía que "no lo dejaba
                     continuar". `ref` viaja oculto (ver arriba), así que
                     este mensaje solo aparece si de verdad hay un error ahí. -->
                <InputError class="mt-2" :message="form.errors.ref" />
            </div>

            <div class="register-actions flex items-center justify-between mt-6" :class="{ 'register-actions--account': currentStep === 0 }">
                <SecondaryButton v-if="currentStep > 0" type="button" @click="goBack">
                    &larr; Atrás
                </SecondaryButton>

                <PrimaryButton
                    class="register-primary-action"
                    :class="{ 'opacity-25': form.processing || quickSending || quickCodeForm.processing || fallbackPasswordForm.processing }"
                    :disabled="!stepIsValid || form.processing || quickSending || quickCodeForm.processing || fallbackPasswordForm.processing"
                >
                    <template v-if="isQuickSignup && STEPS[currentStep] === 'phone'">
                        {{ quickSending ? 'Enviando…' : 'Enviar código →' }}
                    </template>
                    <template v-else-if="isQuickSignup && STEPS[currentStep] === 'code' && showPasswordFallback">
                        {{ fallbackPasswordForm.processing ? 'Creando…' : 'Crear cuenta' }}
                    </template>
                    <template v-else-if="isQuickSignup && STEPS[currentStep] === 'code'">
                        {{ quickCodeForm.processing ? 'Confirmando…' : 'Confirmar' }}
                    </template>
                    <template v-else>
                        {{ currentStep === 0 ? `Continuar como ${accountTypeLabel} →` : (isLastStep ? 'Crear cuenta' : 'Siguiente →') }}
                    </template>
                </PrimaryButton>
            </div>
        </form>

        <!-- Pedido explícito del usuario: "mantengamos el de gmail por si al
             inicio no lo vio" — visible en todo el registro rápido (no solo
             en el primer paso), como alternativa siempre a mano si el
             teléfono/correo no le funcionan. -->
        <template v-if="(currentStep === 0 || isQuickSignup) && $page.props.googleLoginEnabled">
            <div class="mt-6 flex items-center gap-3">
                <div class="flex-1 h-px bg-arka-text-muted/20" />
                <span class="text-xs text-arka-text-muted">o</span>
                <div class="flex-1 h-px bg-arka-text-muted/20" />
            </div>

            <a
                :href="route('auth.google.redirect')"
                class="register-google-button mt-4 flex items-center justify-center gap-3 w-full py-2.5 rounded-arka bg-white text-gray-700 text-sm font-medium hover:bg-gray-100 transition"
            >
                <svg class="h-5 w-5" viewBox="0 0 24 24">
                    <path fill="#4285F4" d="M23.52 12.27c0-.85-.08-1.67-.22-2.45H12v4.64h6.47a5.53 5.53 0 0 1-2.4 3.63v3h3.87c2.27-2.09 3.58-5.17 3.58-8.82Z" />
                    <path fill="#34A853" d="M12 24c3.24 0 5.95-1.07 7.94-2.91l-3.87-3c-1.08.72-2.45 1.15-4.07 1.15-3.13 0-5.78-2.11-6.73-4.96H1.28v3.1A12 12 0 0 0 12 24Z" />
                    <path fill="#FBBC05" d="M5.27 14.28A7.2 7.2 0 0 1 4.89 12c0-.79.14-1.56.38-2.28v-3.1H1.28A12 12 0 0 0 0 12c0 1.94.46 3.77 1.28 5.38l3.99-3.1Z" />
                    <path fill="#EA4335" d="M12 4.77c1.76 0 3.35.61 4.6 1.8l3.44-3.44C17.94 1.19 15.24 0 12 0A12 12 0 0 0 1.28 6.62l3.99 3.1C6.22 6.88 8.87 4.77 12 4.77Z" />
                </svg>
                Continuar con Google
            </a>
        </template>

        <p v-if="currentStep === 0" class="register-login-link">
            ¿Ya tienes cuenta?
            <Link :href="route('login')">Iniciar sesión</Link>
        </p>
    </GuestLayout>
</template>

<style scoped>
.register-heading {
    margin-bottom: 1.1rem;
}

.register-heading h1 {
    color: rgb(var(--arka-text));
    font-size: 1.75rem;
    font-weight: 750;
    line-height: 1.05;
    letter-spacing: -.025em;
}

.register-heading p {
    margin-top: .3rem;
    color: rgb(var(--arka-text-muted));
    font-size: .84rem;
    font-weight: 500;
}

.register-question {
    display: block;
    margin-bottom: .55rem;
    font-size: .88rem;
    font-weight: 700;
}

.register-account-option {
    position: relative;
    display: grid;
    grid-template-columns: 3rem minmax(0, 1fr) 1.1rem;
    align-items: center;
    gap: .8rem;
    min-height: 4.35rem;
    padding: .65rem .9rem;
    border-width: 1px;
    border-radius: .7rem;
    background: rgba(255,255,255,.72);
}

.register-account-icon {
    display: flex;
    width: 3rem;
    height: 3rem;
    align-items: center;
    justify-content: center;
    border-radius: 999px;
    background: rgba(216,248,235,.86);
    color: #078a60;
}

.register-account-icon svg {
    width: 1.55rem;
    height: 1.55rem;
}

.register-account-copy {
    display: flex;
    min-width: 0;
    flex-direction: column;
}

.register-account-copy strong {
    color: #17352f;
    font-size: .92rem;
    font-weight: 700;
}

.register-account-copy small {
    margin-top: .1rem;
    color: #61746d;
    font-size: .72rem;
    font-weight: 500;
    line-height: .95rem;
}

.register-account-chevron {
    width: 1rem;
    height: 1rem;
    color: #385e55;
}

.register-subtype-option {
    display: flex;
    flex-direction: column;
    gap: .15rem;
    background: rgba(255,255,255,.6);
}

.register-subtype-option strong {
    color: #17352f;
    font-size: .82rem;
    font-weight: 700;
}

.register-subtype-option small {
    color: #61746d;
    font-size: .68rem;
    font-weight: 500;
    line-height: .95rem;
}

.register-account-check {
    position: absolute;
    top: -.65rem;
    right: -.55rem;
    display: flex;
    width: 1.45rem;
    height: 1.45rem;
    align-items: center;
    justify-content: center;
    border: 2px solid white;
    border-radius: 999px;
    background: #0b9568;
    color: white;
    font-size: .78rem;
    font-weight: 800;
    box-shadow: 0 4px 10px rgba(7,99,68,.16);
}

.register-actions--account .register-primary-action {
    width: 100%;
    min-height: 2.75rem;
    justify-content: center;
    border-radius: .65rem;
    text-transform: none;
    letter-spacing: 0;
}

.register-google-button {
    border: 1px solid rgba(171,190,183,.62);
}

.register-login-link {
    margin-top: .85rem;
    color: rgb(var(--arka-text-muted));
    font-size: .75rem;
    text-align: center;
}

.register-login-link a {
    margin-left: .35rem;
    color: rgb(var(--arka-primary));
    font-weight: 700;
}

@media (min-width: 1024px) {
    .register-progress {
        margin-bottom: 1rem;
    }

    .register-account-options {
        gap: .5rem;
    }

    details {
        display: none;
    }
}

@media (min-width: 1024px) and (max-height: 720px) {
    .register-progress {
        margin-bottom: .65rem;
    }

    .register-heading {
        margin-bottom: .65rem;
    }

    .register-heading h1 {
        font-size: 1.55rem;
    }

    .register-heading p {
        margin-top: .18rem;
        font-size: .78rem;
    }

    .register-question {
        margin-bottom: .35rem;
    }

    .register-account-option {
        grid-template-columns: 2.55rem minmax(0, 1fr) 1rem;
        min-height: 3.65rem;
        padding: .42rem .75rem;
    }

    .register-account-icon {
        width: 2.45rem;
        height: 2.45rem;
    }

    .register-account-icon svg {
        width: 1.35rem;
        height: 1.35rem;
    }

    .register-actions {
        margin-top: .8rem;
    }

    .register-google-button {
        margin-top: .65rem;
    }

    .register-login-link {
        margin-top: .5rem;
    }
}
</style>
