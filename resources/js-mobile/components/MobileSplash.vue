<script setup>
// Se importa el archivo oficial para que Vite lo incluya en el paquete de
// Capacitor (misma imagen que usa el splash de la web).
import logoUrl from '../../../public/img/logo-arka01.png';
</script>

<!--
    Pantalla de arranque de la app de pasajeros. Es el mismo diseño que el
    splash de la web (`resources/js/Components/SplashScreen.vue`) y que el de
    la app de motorizados (`lib/widgets/arka_splash.dart` del proyecto
    Flutter): degradado verde profundo, halo que late detrás del logo y el
    logo respirando. El spec completo está en Arka01_Identidad_Visual.md,
    sección 4.

    Antes acá había una variante propia: logo chico (2,85rem de alto), el
    eslogan en versalitas y una barra de progreso. Se veía bien, pero no era
    la marca que presenta la web, así que al abrir una u otra la app parecía
    de dos productos distintos.
-->
<template>
    <div class="mobile-splash" role="status" aria-label="Abriendo Arka01">
        <div class="splash-halo">
            <img :src="logoUrl" alt="Arka01" class="splash-logo" decoding="async">
        </div>
    </div>
</template>

<style scoped>
.mobile-splash {
    position: fixed;
    z-index: 1000;
    inset: 0;
    min-height: 100dvh;
    display: grid;
    padding: env(safe-area-inset-top) 2rem env(safe-area-inset-bottom);
    place-items: center;
    background:
        radial-gradient(circle at 50% 44%, rgba(52, 211, 153, .16), transparent 34%),
        linear-gradient(155deg, #0c2118 0%, #07120d 58%, #030806 100%);
}

/* El halo son dos manchas difuminadas detrás del logo: la de afuera late y la
   de adentro queda fija, para que el pulso tenga cuerpo y no parezca una luz
   que se prende y se apaga. */
.splash-halo {
    position: relative;
    display: grid;
    width: min(82vw, 340px);
    min-height: 180px;
    place-items: center;
    isolation: isolate;
}

.splash-halo::before,
.splash-halo::after {
    position: absolute;
    z-index: -1;
    content: '';
    pointer-events: none;
    border-radius: 999px;
}

.splash-halo::before {
    width: 88%;
    height: 76%;
    background: radial-gradient(ellipse, rgba(52, 211, 153, .24) 0%, rgba(20, 125, 88, .10) 44%, transparent 74%);
    filter: blur(24px);
    animation: splash-glow 1.8s ease-in-out infinite alternate;
}

.splash-halo::after {
    width: 58%;
    height: 42%;
    background: rgba(110, 231, 183, .13);
    filter: blur(34px);
}

.splash-logo {
    position: relative;
    width: min(72vw, 285px);
    height: auto;
    animation: splash-breathe 1.5s ease-in-out infinite alternate;
    filter:
        drop-shadow(0 0 10px rgba(52, 211, 153, .20))
        drop-shadow(0 10px 24px rgba(0, 0, 0, .28));
}

@keyframes splash-breathe {
    from { opacity: .82; transform: scale(.985); }
    to { opacity: 1; transform: scale(1); }
}

@keyframes splash-glow {
    from { opacity: .62; transform: scale(.92); }
    to { opacity: 1; transform: scale(1.04); }
}

/* Si el sistema pide reducir movimiento, el splash se queda quieto. */
@media (prefers-reduced-motion: reduce) {
    .splash-logo,
    .splash-halo::before { animation: none; }
}
</style>
