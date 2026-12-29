<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import MobileBrand from './MobileBrand.vue';
import MobileThemeToggle from './MobileThemeToggle.vue';
import AppIcon from './ui/AppIcon.vue';
import AppAvatar from './ui/AppAvatar.vue';
import AppSheet from './ui/AppSheet.vue';
import { initPushNotifications } from '../services/push';
import { tapFeedback } from '../services/feedback';
import { getStoredUser } from '../services/auth';

// Estructura común de toda pantalla autenticada: encabezado, contenido y barra
// inferior con el botón central (feedback del usuario: botón flotante al
// centro y hoja inferior, no un menú lateral).
const props = defineProps({
    role: { type: String, default: 'cliente' },
    userName: { type: String, default: '' },
    // Encabezado contextual: con `title`, el encabezado muestra el título de
    // la pantalla y una flecha para volver, en vez de la marca. Antes cada
    // vista dibujaba su propio "‹" y su propio título dentro del contenido, con
    // un tamaño distinto en cada una.
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    back: { type: [Boolean, Object, String], default: false },
    // `flush` deja el contenido a pantalla completa, sin padding ni scroll
    // propio: lo usan las pantallas de mapa, que manejan su propio layout.
    flush: { type: Boolean, default: false },
    hideNav: { type: Boolean, default: false },
});

const route = useRoute();
const router = useRouter();

// Notificaciones push nativas (pedido explícito del usuario: "para las
// carreras o solicitudes"): MobileShell está en toda pantalla autenticada, así
// que es el único lugar que hace falta tocar — el candado de módulo dentro de
// initPushNotifications() evita pedir permiso y registrar de nuevo en cada
// navegación (MobileShell se remonta en cada pantalla).
const isCourier = ref(false);
onMounted(async () => {
    initPushNotifications(router);
    isCourier.value = Boolean((await getStoredUser())?.is_courier);
});

const quickOpen = ref(false);
const isDriver = computed(() => props.role === 'conductor');
const isCooperative = computed(() => props.role === 'cooperativa');

const navItems = computed(() => isDriver.value ? [
    { name: 'home', label: 'Inicio', icon: 'home' },
    { name: 'incoming-rides', label: 'Solicitudes', icon: 'bell' },
    { name: 'quick', label: 'Más', icon: 'grid', primary: true },
    { name: 'driver-clients', label: 'Clientes', icon: 'users' },
    { name: 'profile', label: 'Perfil', icon: 'user' },
] : isCooperative.value ? [
    { name: 'home', label: 'Inicio', icon: 'home' },
    { name: 'cooperatives', label: 'Red', icon: 'building' },
    { name: 'quick', label: 'Gestionar', icon: 'grid', primary: true },
    { name: 'plan', label: 'Plan', icon: 'crown' },
    { name: 'profile', label: 'Perfil', icon: 'user' },
] : [
    { name: 'home', label: 'Inicio', icon: 'home' },
    { name: 'fleet', label: 'Flotas', icon: 'users' },
    { name: 'quick', label: 'Pedir', icon: 'plus', primary: true },
    { name: 'ride-history', label: 'Carreras', icon: 'car' },
    { name: 'profile', label: 'Perfil', icon: 'user' },
]);

// Qué pestaña se ve activa en pantallas que no están en la barra: seguir una
// carrera resalta "Viajes" (cliente) o "Solicitudes" (conductor), para que no
// quede ninguna pestaña marcada mientras estás claramente dentro de un flujo.
const ADOPTED_BY = {
    'ride-status': { cliente: 'ride-history', conductor: 'incoming-rides' },
    'active-ride': { cliente: 'ride-history', conductor: 'incoming-rides' },
    'request-ride': { cliente: 'quick' },
    'driver-status': { conductor: 'home' },
    'driver-profile': { conductor: 'profile' },
    'driver-stats': { conductor: 'profile' },
    'saved-routes': { cliente: 'ride-history' },
};

function active(item) {
    if (route.name === item.name) return true;
    const adopted = ADOPTED_BY[route.name]?.[props.role];
    return Boolean(adopted) && adopted === item.name;
}

const quickActions = computed(() => isDriver.value ? [
    { name: 'driver-status', label: 'Conectarme', copy: 'Activa o pausa tu disponibilidad', icon: 'power' },
    { name: 'incoming-rides', label: 'Solicitudes', copy: 'Carreras esperando respuesta', icon: 'bell' },
    { name: 'driver-clients', label: 'Mis clientes', copy: 'Invitaciones y cartera de confianza', icon: 'users' },
    { name: 'driver-profile', label: 'Perfil de conductor', copy: 'Vehículo, tarifa y documentos', icon: 'id-card' },
    { name: 'driver-stats', label: 'Indicadores', copy: 'Ganancias, medallas e historial', icon: 'award' },
    { name: 'cooperative-invitations', label: 'Cooperativas', copy: 'Vínculos e invitaciones', icon: 'building' },
    { name: 'trust-circle', label: 'Círculo de confianza', copy: 'Quiénes ven tu viaje', icon: 'heart' },
    { name: 'express-routes', label: 'Expresos', copy: 'Rutas fijas de tus clientes', icon: 'zap' },
    { name: 'support', label: 'Soporte', copy: 'Ayuda y contacto', icon: 'headset' },
] : isCooperative.value ? [
    { name: 'profile', label: 'Datos de la cuenta', copy: 'Identidad y seguridad', icon: 'id-card' },
    { name: 'cooperatives', label: 'Directorio', copy: 'Consulta la red de cooperativas', icon: 'building' },
    { name: 'plan', label: 'Plan institucional', copy: 'Beneficios y límites disponibles', icon: 'crown' },
    { name: 'support', label: 'Soporte', copy: 'Ayuda para completar la validación', icon: 'headset' },
] : [
    { name: 'request-ride', label: 'Pedir carrera', copy: 'Ahora o programada', icon: 'car', featured: true },
    { name: 'fleet', label: 'Mis flotas', copy: 'Conductores de confianza', icon: 'users' },
    { name: 'directory', label: 'Buscar conductores', copy: 'Directorio público verificado', icon: 'search' },
    { name: 'saved-routes', label: 'Mis rutas', copy: 'Destinos frecuentes', icon: 'pin' },
    { name: 'cooperatives', label: 'Cooperativas', copy: 'Explora y únete a una', icon: 'building' },
    { name: 'van-trips', label: 'Van y buseta', copy: 'Viajes compartidos por asientos', icon: 'van' },
    { name: 'express-routes', label: 'Expresos', copy: 'Publica una ruta fija', icon: 'zap' },
    { name: 'trust-circle', label: 'Círculo de confianza', copy: 'Familiares que verán tu viaje', icon: 'heart' },
    { name: 'trusted-contacts', label: 'Contactos de confianza', copy: 'Personas para alertas SOS', icon: 'shield' },
    { name: 'coupons', label: 'Cupones', copy: 'Beneficios disponibles', icon: 'ticket' },
    { name: 'plan', label: 'Mi plan', copy: 'Suscripción y beneficios', icon: 'crown' },
    { name: 'support', label: 'Soporte', copy: 'Ayuda y contacto', icon: 'headset' },
]);

// Ser motorizado es una capacidad adicional: este acceso no reemplaza el
// flujo principal de pasajero o conductor de la misma cuenta.
const visibleQuickActions = computed(() => isCourier.value
    ? [{ name: 'courier-deliveries', label: 'Mis entregas', copy: 'Ofertas y entregas en curso', icon: 'luggage' }, ...quickActions.value]
    : quickActions.value);

function openQuick() {
    tapFeedback();
    quickOpen.value = true;
}

function openAction(name) {
    quickOpen.value = false;
    router.push({ name });
}

function goBack() {
    if (typeof props.back === 'object' || typeof props.back === 'string') {
        router.push(props.back);
        return;
    }
    if (window.history.state?.back) router.back();
    else router.push({ name: 'home' });
}
</script>

<template>
    <div class="app-shell">
        <header class="app-header" :class="{ 'app-header--titled': title }">
            <button v-if="back" type="button" class="header-back" aria-label="Volver" @click="goBack">
                <AppIcon name="chevron-left" :size="22" :stroke="2.1" />
            </button>

            <div v-if="title" class="header-title">
                <h1 class="ui-section-title ui-clamp-1">{{ title }}</h1>
                <p v-if="subtitle" class="ui-dim ui-clamp-1">{{ subtitle }}</p>
            </div>
            <MobileBrand v-else compact />

            <div class="header-actions">
                <slot name="header-action" />
                <RouterLink :to="{ name: 'directory' }" class="header-action" aria-label="Buscar conductores">
                    <AppIcon name="search" :size="21" />
                </RouterLink>
                <RouterLink :to="{ name: 'support' }" class="header-action" aria-label="Ayuda">
                    <AppIcon name="help" :size="20" />
                </RouterLink>
                <MobileThemeToggle />
                <RouterLink :to="{ name: 'profile' }" class="header-avatar" aria-label="Abrir perfil">
                    <AppAvatar :name="userName" :size="34" />
                </RouterLink>
            </div>
        </header>

        <div class="app-viewport" :class="{ flush }">
            <slot />
        </div>

        <nav v-if="!hideNav" class="bottom-nav" aria-label="Navegación principal">
            <template v-for="item in navItems" :key="item.name">
                <button
                    v-if="item.primary"
                    type="button"
                    class="nav-item nav-item--primary"
                    :aria-expanded="quickOpen"
                    :aria-label="`${item.label}: abrir accesos rápidos`"
                    @click="openQuick"
                >
                    <span class="nav-fab"><AppIcon :name="item.icon" :size="24" :stroke="2.2" /></span>
                    <span class="nav-text">{{ item.label }}</span>
                </button>
                <RouterLink
                    v-else
                    :to="{ name: item.name }"
                    class="nav-item"
                    :class="{ active: active(item) }"
                >
                    <span class="nav-icon"><AppIcon :name="item.icon" :size="21" /></span>
                    <span class="nav-text">{{ item.label }}</span>
                </RouterLink>
            </template>
        </nav>

        <AppSheet
            :open="quickOpen"
            :eyebrow="'Accesos rápidos'"
            :title="isDriver || isCooperative ? '¿Qué quieres gestionar?' : '¿Qué quieres hacer?'"
            @close="quickOpen = false"
        >
            <div class="quick-grid">
                <button
                    v-for="action in visibleQuickActions"
                    :key="action.name"
                    type="button"
                    class="quick-item"
                    :class="{ featured: action.featured }"
                    @click="openAction(action.name)"
                >
                    <span class="quick-item__icon"><AppIcon :name="action.icon" :size="20" /></span>
                    <span class="quick-item__copy">
                        <strong>{{ action.label }}</strong>
                        <small>{{ action.copy }}</small>
                    </span>
                </button>
            </div>
        </AppSheet>
    </div>
</template>

<style scoped>
.app-shell {
    height: 100dvh;
    min-height: 0;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background:
        radial-gradient(circle at 12% 0%, rgba(23, 139, 98, .10) 0%, transparent 30%),
        radial-gradient(circle at 92% 22%, rgba(52, 211, 153, .07) 0%, transparent 24%),
        linear-gradient(180deg, #f8faf9 0%, #f2f6f4 52%, #edf2ef 100%);
}

.app-header {
    position: relative;
    z-index: var(--z-chrome);
    flex: 0 0 auto;
    height: calc(3.75rem + env(safe-area-inset-top));
    padding: env(safe-area-inset-top) var(--sp-4) 0;
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    border-bottom: 1px solid var(--arka-border);
    background: var(--arka-chrome);
    backdrop-filter: blur(18px);
}

.app-header--titled { padding-left: var(--sp-2); }

.header-back {
    flex: 0 0 auto;
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-text);
}

.header-back:active { background: var(--arka-surface); }

.header-title { min-width: 0; flex: 1 1 auto; display: grid; }
.header-title p { font-size: var(--fs-xs); }

.header-actions { margin-left: auto; display: flex; align-items: center; gap: var(--sp-2); }
.header-action {
    width: 2.35rem;
    height: 2.35rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    color: var(--arka-muted);
    text-decoration: none;
}
.header-action:active { background: var(--arka-surface); }
.header-avatar { display: grid; border-radius: 50%; text-decoration: none; }

.app-viewport {
    position: relative;
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    overflow-x: hidden;
    overflow-y: auto;
    overscroll-behavior-y: contain;
    -webkit-overflow-scrolling: touch;
    scrollbar-gutter: stable;
}

/* Las pantallas de mapa se montan acá sin scroll propio: el mapa llena el
   espacio y el panel inferior se encarga del contenido. */
.app-viewport.flush { overflow: hidden; display: flex; flex-direction: column; }

/* En los flujos con mapa, el panel es una capa sobre el mapa, no un hermano
   que le quite altura. Así el mapa conserva toda la pantalla visible y la
   hoja se comporta como la versión web al deslizarse encima. */
.app-viewport.flush { position: relative; display: block; }
.app-viewport.flush > .map-area {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
}
.app-viewport.flush > .map-sheet {
    position: absolute;
    right: 0;
    bottom: 0;
    left: 0;
    width: 100%;
}

.bottom-nav {
    position: relative;
    z-index: var(--z-chrome);
    flex: 0 0 auto;
    min-height: var(--nav-h);
    padding: .3rem .25rem env(safe-area-inset-bottom);
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    border-top: 1px solid var(--arka-border);
    background: var(--arka-chrome);
    backdrop-filter: blur(20px);
}

.nav-item {
    min-width: 0;
    border: 0;
    background: transparent;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: .1rem;
    color: var(--arka-faint);
    text-decoration: none;
    transition: color var(--t-fast) linear;
}

.nav-text {
    font-size: var(--fs-micro);
    font-weight: 700;
    letter-spacing: .01em;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* La pestaña activa se marca con una pastilla detrás del ícono, no solo con un
   cambio de color: se distingue también en pantallas con mucho brillo o para
   quien no diferencia bien el verde del gris. */
.nav-icon {
    width: 3.1rem;
    height: 1.9rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-full);
    transition: background var(--t-base) var(--ease-out);
}

.nav-item.active { color: var(--arka-primary); }
.nav-item.active .nav-icon { background: var(--arka-primary-soft); }

.nav-item--primary { color: var(--arka-primary); }

.nav-fab {
    width: 3.4rem;
    height: 3.4rem;
    margin-top: -1.3rem;
    display: grid;
    place-items: center;
    border: 3px solid var(--arka-chrome);
    border-radius: 50%;
    background: var(--arka-primary);
    color: var(--arka-on-primary);
    box-shadow: var(--sh-brand);
    transition: transform var(--t-fast) var(--ease-spring);
}

.nav-item--primary:active .nav-fab { transform: scale(.93); }
.nav-item--primary .nav-text { display: none; }

/* Menú rápido */
.quick-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }

.quick-item {
    min-width: 0;
    padding: var(--sp-3);
    display: grid;
    gap: var(--sp-2);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    text-align: left;
    transition: transform var(--t-fast) var(--ease-out), border-color var(--t-fast) linear;
}

.quick-item:active { transform: scale(.98); border-color: var(--arka-primary-ring); }

/* La acción principal del rol ocupa el ancho completo y lleva el color de
   marca: es la que se busca el 90% de las veces que se abre este menú. */
.quick-item.featured {
    grid-column: 1 / -1;
    grid-template-columns: auto 1fr;
    align-items: center;
    border-color: var(--arka-primary-ring);
    background: var(--arka-primary-soft);
}

.quick-item__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.quick-item.featured .quick-item__icon { background: var(--arka-primary); color: var(--arka-on-primary); }
.quick-item__copy { min-width: 0; display: grid; gap: .1rem; }
.quick-item__copy strong { font-size: var(--fs-sm); font-weight: 750; }
.quick-item__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.35; }

@media (max-width: 360px) {
    .quick-grid { grid-template-columns: 1fr; }
}
</style>
