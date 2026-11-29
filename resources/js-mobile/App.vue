<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { App as CapacitorApp } from '@capacitor/app';
import { useRouter } from 'vue-router';
import MobileSplash from './components/MobileSplash.vue';
import ToastHost from './components/ui/ToastHost.vue';
import { closeTopOverlay } from './services/overlays';
import { installGoogleReturnHandler } from './services/googleAuth';

const router = useRouter();
const showSplash = ref(true);
// Dirección de la transición entre pantallas: avanzar entra desde la derecha,
// volver desde la izquierda. Sin esto, todas las navegaciones se veían igual y
// no quedaba claro si se estaba entrando o saliendo de un paso del flujo.
const transition = ref('nav-forward');
let removeListener;
let splashTimer;

// Vue Router no dice si una navegación fue "atrás" o "adelante", pero el
// historial del navegador sí: guarda una posición creciente por entrada. Si la
// posición nueva es menor que la anterior, se volvió.
let lastPosition = window.history.state?.position ?? 0;

router.afterEach(() => {
    const position = window.history.state?.position ?? 0;
    transition.value = position < lastPosition ? 'nav-back' : 'nav-forward';
    lastPosition = position;
});

onMounted(async () => {
    // El splash nativo de Android cubre el arranque; este lo releva mientras
    // Vue resuelve sesión y primera ruta, y además presenta la marca.
    await router.isReady();

    // La vuelta de "Continuar con Google" se escucha acá, en la raíz, y no en
    // la pantalla de login: Android puede matar la app mientras el navegador
    // está adelante, y entonces el deep link la arranca de cero sin que esa
    // pantalla llegue a montarse a tiempo. Ver services/googleAuth.js.
    installGoogleReturnHandler(router);
    // 1,8s, el mismo piso que la web y que la app de motorizados (ver
    // Arka01_Identidad_Visual.md, sección 4). Con los 450ms de antes la marca
    // alcanzaba a parpadear nomás, que se lee como un error de carga.
    splashTimer = window.setTimeout(() => {
        showSplash.value = false;
    }, 1800);

    // Botón Atrás de Android (roadmap Hito 4): sin esto, Capacitor sale de la
    // app directo sin importar en qué pantalla esté.
    const handle = await CapacitorApp.addListener('backButton', () => {
        // Bug encontrado probando en el emulador: con el teclado abierto
        // (ej. llenando el registro) Atrás salía de la app entera en vez de
        // solo cerrar el teclado — el WebView no siempre consume el back antes
        // de que llegue acá. Si hay un campo de texto enfocado, este toque de
        // Atrás solo le saca el foco (cierra el teclado); recién el siguiente
        // navega o cierra la app.
        const focused = document.activeElement;
        if (focused && (focused.tagName === 'INPUT' || focused.tagName === 'TEXTAREA' || focused.tagName === 'SELECT')) {
            focused.blur();
            return;
        }

        // Si hay una hoja o un menú abierto, Atrás cierra eso primero: es lo
        // que se espera en Android, y evita dejar una hoja flotando sobre una
        // pantalla que ya cambió.
        if (closeTopOverlay()) return;

        if (window.history.state?.back) {
            router.back();
        } else {
            CapacitorApp.exitApp();
        }
    });
    removeListener = () => handle.remove();
});

onUnmounted(() => {
    window.clearTimeout(splashTimer);
    removeListener?.();
});
</script>

<template>
    <div class="app-root">
        <RouterView v-slot="{ Component, route }">
            <Transition :name="transition">
                <component :is="Component" :key="route.path" />
            </Transition>
        </RouterView>
    </div>

    <ToastHost />

    <Transition name="splash-fade">
        <MobileSplash v-if="showSplash" />
    </Transition>
</template>

<style>
/* Contenedor de posicionamiento de la transición: durante los ~220ms en que
   convivan dos pantallas, la que entra se monta encima en posición absoluta
   (ver .nav-forward-enter-active en styles.css). */
.app-root { position: relative; width: 100%; height: 100%; overflow: hidden; }
.splash-fade-leave-active { transition: opacity 600ms ease; }
.splash-fade-leave-to { opacity: 0; }
</style>
