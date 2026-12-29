<script setup>
import { computed } from 'vue';

// Un ícono por concepto, siempre el mismo (Arka01_Identidad_Visual.md §3).
//
// Antes la app móvil usaba caracteres de texto como íconos (♙ ▱ ⌂ ◎ ϟ ▥ ☎ ⌖ ➤
// 🆘 ★ ×) en el menú rápido, el registro y las acciones del viaje. Eso traía
// tres problemas reales: cada dispositivo los dibuja con una fuente distinta
// (el mismo botón se veía diferente en dos teléfonos), el lector de pantalla
// los lee como texto suelto, y no respetan el grosor ni el color del resto de
// la interfaz. Acá todos son SVG de 24x24 con el mismo grosor de trazo y
// `currentColor`, así heredan el color de donde se usan y se ven idénticos en
// todos lados.
//
// El markup de cada ícono es una constante de este archivo (nunca entra nada
// del servidor ni del usuario acá), por eso se puede inyectar con v-html sin
// riesgo: es la forma compacta de tener un set grande sin un archivo por ícono.

const ICONS = {
    // --- Navegación y estructura ---
    home: '<path d="M3.5 10.5 12 4l8.5 6.5V19a1.5 1.5 0 0 1-1.5 1.5h-4v-6h-6v6H5A1.5 1.5 0 0 1 3.5 19v-8.5Z"/>',
    menu: '<path d="M4 7h16M4 12h16M4 17h16"/>',
    dots: '<circle cx="5.5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="18.5" cy="12" r="1.4"/>',
    grid: '<rect x="4" y="4" width="7" height="7" rx="2"/><rect x="13" y="4" width="7" height="7" rx="2"/><rect x="4" y="13" width="7" height="7" rx="2"/><rect x="13" y="13" width="7" height="7" rx="2"/>',
    plus: '<path d="M12 5.5v13M5.5 12h13"/>',
    minus: '<path d="M5.5 12h13"/>',
    close: '<path d="m6.5 6.5 11 11m0-11-11 11"/>',
    check: '<path d="m5 12.8 4.6 4.5L19 7.5"/>',
    'check-circle': '<circle cx="12" cy="12" r="8.5"/><path d="m8.3 12.2 2.6 2.5 4.8-5"/>',
    'chevron-right': '<path d="m9.5 6 6 6-6 6"/>',
    'chevron-left': '<path d="m14.5 6-6 6 6 6"/>',
    'chevron-down': '<path d="m6 9.5 6 6 6-6"/>',
    'chevron-up': '<path d="m6 14.5 6-6 6 6"/>',
    'arrow-right': '<path d="M4.5 12h15m0 0L14 6.5M19.5 12 14 17.5"/>',
    'arrow-left': '<path d="M19.5 12h-15m0 0L10 6.5M4.5 12 10 17.5"/>',
    'arrow-up': '<path d="M12 19.5v-15m0 0L6.5 10M12 4.5 17.5 10"/>',
    refresh: '<path d="M19.5 12a7.5 7.5 0 1 1-2.6-5.7M19.5 4.5V9h-4.5"/>',

    // --- Movilidad ---
    car: '<path d="M6.6 17 8 11.3a2.4 2.4 0 0 1 2.3-1.8h3.4a2.4 2.4 0 0 1 2.3 1.8L17.4 17M4.5 13.8h15M7.5 17v1.8m9-1.8v1.8M5 17h14"/><circle cx="8.6" cy="14.6" r=".9"/><circle cx="15.4" cy="14.6" r=".9"/>',
    van: '<rect x="3.5" y="7" width="17" height="9.5" rx="2"/><path d="M3.5 12h17M9 7v5M7 16.5v1.6m10-1.6v1.6"/>',
    pin: '<path d="M12 21s6.5-5.8 6.5-10.3a6.5 6.5 0 0 0-13 0C5.5 15.2 12 21 12 21Z"/><circle cx="12" cy="10.6" r="2.4"/>',
    navigation: '<path d="M20 4 4 10.5l7 2.5 2.5 7L20 4Z"/>',
    flag: '<path d="M6.5 21V4m0 1.2h10.8l-2 3.9 2 3.9H6.5"/>',
    locate: '<circle cx="12" cy="12" r="3.2"/><circle cx="12" cy="12" r="7.6"/><path d="M12 2.4v2.2M12 19.4v2.2M2.4 12h2.2M19.4 12h2.2"/>',
    route: '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6H14a3.5 3.5 0 0 1 0 7h-4a3.5 3.5 0 0 0 0 7h5.5"/>',
    map: '<path d="m3.5 7 5.5-2.5 6 2.5L20.5 4.5V17l-5.5 2.5-6-2.5L3.5 19.5V7Z"/><path d="M9 4.5v12.5M15 7v12.5"/>',
    speed: '<path d="M20 15a8.5 8.5 0 1 0-16 0"/><path d="M12 12.5 15.5 9"/><circle cx="12" cy="13.2" r="1.3"/>',

    // --- Personas ---
    user: '<circle cx="12" cy="8.5" r="3.4"/><path d="M5.5 20a6.5 6.5 0 0 1 13 0"/>',
    users: '<circle cx="9" cy="8.5" r="3.2"/><path d="M3.2 19.5a5.8 5.8 0 0 1 11.6 0M16.4 6.6a3 3 0 0 1 0 5.8m1 2.1a5 5 0 0 1 3.5 5"/>',
    'user-plus': '<circle cx="9.5" cy="8.5" r="3.2"/><path d="M3.5 19.5a6 6 0 0 1 12 0M18 7.5v5M15.5 10h5"/>',
    'id-card': '<rect x="3" y="5.5" width="18" height="13" rx="2.5"/><circle cx="8.8" cy="11.2" r="2.1"/><path d="M5.3 16.3a3.7 3.7 0 0 1 7 0M14.6 10h4m-4 3.2h4"/>',
    building: '<path d="M5.5 20.5V5.5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v15M15.5 10h2.5a1 1 0 0 1 1 1v9.5M3.5 20.5h17M8.8 8h1.4m1.6 0h1.4M8.8 11.5h1.4m1.6 0h1.4M8.8 15h1.4m1.6 0h1.4"/>',
    heart: '<path d="M12 19.8s-7.2-4.4-7.2-9.3A3.9 3.9 0 0 1 12 8a3.9 3.9 0 0 1 7.2 2.5c0 4.9-7.2 9.3-7.2 9.3Z"/>',

    // --- Tiempo y agenda ---
    clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.3V12l3.2 2"/>',
    calendar: '<rect x="3.5" y="5.5" width="17" height="15" rx="2.5"/><path d="M8 3.5v4m8-4v4M3.5 10.5h17"/>',
    history: '<path d="M3.8 12a8.2 8.2 0 1 0 2.5-5.9M3.5 4.5V10h5.5"/><path d="M12 8.2V12l3 1.8"/>',

    // --- Dinero ---
    cash: '<rect x="3" y="7" width="18" height="10" rx="2.2"/><circle cx="12" cy="12" r="2.4"/><path d="M6.6 12h.1m10.7 0h.1"/>',
    transfer: '<path d="M4.5 9h12.6l-3.3-3.3M19.5 15H6.9l3.3 3.3"/>',
    wallet: '<rect x="3.5" y="6.5" width="17" height="12" rx="2.5"/><path d="M3.5 10.8h17M16.2 14.8h1.6"/>',
    receipt: '<path d="M6 3.5h12v17l-3-1.8-3 1.8-3-1.8-3 1.8v-17Z"/><path d="M9 8.2h6m-6 3.6h6m-6 3.6h3"/>',
    ticket: '<path d="M3.5 9.6V7a1.5 1.5 0 0 1 1.5-1.5h14A1.5 1.5 0 0 1 20.5 7v2.6a2.4 2.4 0 0 0 0 4.8V17a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 17v-2.6a2.4 2.4 0 0 0 0-4.8Z"/>',
    tag: '<path d="M11 3.5H4.5A1 1 0 0 0 3.5 4.5V11l9.5 9.5 7.5-7.5L11 3.5Z"/><circle cx="7.6" cy="7.6" r="1.3"/>',

    // --- Comunicación ---
    chat: '<path d="M20.5 11.8c0 3.9-3.8 7.1-8.5 7.1-1 0-2-.1-2.9-.4L4.5 20.4l1.2-3.3a7 7 0 0 1-2.2-5.3c0-3.9 3.8-7.2 8.5-7.2s8.5 3.3 8.5 7.2Z"/>',
    send: '<path d="m20 4-7 16-2.4-6.6L4 11l16-7Z"/><path d="m20 4-9.4 9.4"/>',
    phone: '<path d="M7.6 4.5h1.9l1.3 3.2-1.8 1.4a9.5 9.5 0 0 0 4.9 4.9l1.4-1.8 3.2 1.3v1.9a2 2 0 0 1-2.2 2A13.5 13.5 0 0 1 5.6 6.7a2 2 0 0 1 2-2.2Z"/>',
    mail: '<rect x="3.5" y="5.5" width="17" height="13" rx="2.5"/><path d="m4.6 7.6 7.4 5.4 7.4-5.4"/>',
    bell: '<path d="M18 16.6H6l1.4-2.3V11a4.6 4.6 0 0 1 9.2 0v3.3l1.4 2.3Z"/><path d="M10 19.4a2.2 2.2 0 0 0 4 0"/>',
    headset: '<path d="M4.6 14v-1.9a7.4 7.4 0 0 1 14.8 0V14"/><rect x="2.8" y="13.4" width="3.6" height="5.6" rx="1.6"/><rect x="17.6" y="13.4" width="3.6" height="5.6" rx="1.6"/>',

    // --- Estado y seguridad ---
    shield: '<path d="M12 3.5 5.5 6v5.3c0 4.4 2.7 7.7 6.5 9.2 3.8-1.5 6.5-4.8 6.5-9.2V6L12 3.5Z"/><path d="m9.3 11.8 1.9 1.9 3.5-3.6"/>',
    lock: '<rect x="5" y="10.5" width="14" height="9.6" rx="2.2"/><path d="M8.2 10.5V7.8a3.8 3.8 0 0 1 7.6 0v2.7"/>',
    alert: '<path d="M12 4.5 3 19.5h18L12 4.5Z"/><path d="M12 10v4.1m0 2.5v.1"/>',
    info: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.4M12 7.8v.1"/>',
    siren: '<path d="M7 16.6v-4.2a5 5 0 0 1 10 0v4.2M4.6 19.6h14.8M12 4.2V2.2m6.4 3.3 1.4-1.4M5.6 5.5 4.2 4.1"/>',
    star: '<path d="m12 4.4 2.4 4.9 5.4.8-3.9 3.8.9 5.4-4.8-2.6-4.8 2.6.9-5.4-3.9-3.8 5.4-.8L12 4.4Z"/>',
    award: '<circle cx="12" cy="9.3" r="5"/><path d="m9 13.6-1.5 6.4 4.5-2.7 4.5 2.7-1.5-6.4"/>',
    crown: '<path d="M4 17.8h16M4.3 6.8 8 11l4-5.6 4 5.6 3.7-4.2-1.7 9.4H6L4.3 6.8Z"/>',
    zap: '<path d="M13.6 3 6 13.6h4.6L10 21l7.6-10.6H13L13.6 3Z"/>',
    power: '<path d="M12 3.4v8.3M17.7 6.3a8 8 0 1 1-11.4 0"/>',

    // --- Objetos y acciones ---
    luggage: '<rect x="5.5" y="8" width="13" height="11.6" rx="2.2"/><path d="M9.6 8V5.8a1.5 1.5 0 0 1 1.5-1.5h1.8a1.5 1.5 0 0 1 1.5 1.5V8M9.6 19.6V21m4.8-1.4V21"/>',
    briefcase: '<rect x="3.5" y="8" width="17" height="11" rx="2.2"/><path d="M9 8V6.6A1.5 1.5 0 0 1 10.5 5h3A1.5 1.5 0 0 1 15 6.6V8M3.5 12.6h17"/>',
    search: '<circle cx="11" cy="11" r="6.2"/><path d="m15.6 15.6 4.1 4.1"/>',
    help: '<circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.2a2.5 2.5 0 1 1 4.1 1.9c-.9.7-1.7 1.2-1.7 2.5M12 17.2v.1"/>',
    sliders: '<path d="M4.5 8h8.5m3.8 0h2.7M4.5 16h2.7m3.8 0h8.5"/><circle cx="14.8" cy="8" r="1.9"/><circle cx="9" cy="16" r="1.9"/>',
    edit: '<path d="M5 19h4l10-10-4-4L5 15v4Z"/><path d="m13.6 6.4 4 4"/>',
    trash: '<path d="M5.5 7.5h13m-10 0V5.8a1.3 1.3 0 0 1 1.3-1.3h4.4a1.3 1.3 0 0 1 1.3 1.3v1.7M7.2 7.5l.8 11.2a1.5 1.5 0 0 0 1.5 1.4h5a1.5 1.5 0 0 0 1.5-1.4l.8-11.2"/>',
    camera: '<path d="M4 8.6h3l1.5-2.1h7L17 8.6h3v9.9a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 18.5V8.6Z"/><circle cx="12" cy="13.5" r="3.2"/>',
    upload: '<path d="M12 16.4V4.6m0 0-4 4m4-4 4 4M4.6 16.8v1.7a2 2 0 0 0 2 2h10.8a2 2 0 0 0 2-2v-1.7"/>',
    download: '<path d="M12 4.6v11.8m0 0 4-4m-4 4-4-4M4.6 16.8v1.7a2 2 0 0 0 2 2h10.8a2 2 0 0 0 2-2v-1.7"/>',
    eye: '<path d="M2.8 12S6.3 6.2 12 6.2 21.2 12 21.2 12 17.7 17.8 12 17.8 2.8 12 2.8 12Z"/><circle cx="12" cy="12" r="2.8"/>',
    'eye-off': '<path d="m4 4 16 16"/><path d="M9.7 9.8a2.8 2.8 0 0 0 3.9 3.9M6.5 6.9C4.2 8.4 2.8 12 2.8 12s3.5 5.8 9.2 5.8c1.8 0 3.4-.6 4.7-1.4m2.2-2.2c1.1-1.3 1.7-2.2 1.7-2.2s-3.5-5.8-9.2-5.8c-.5 0-1 0-1.5.2"/>',
    logout: '<path d="M14 7.5V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2v-1.5M10.5 12h9.5m-3-3 3 3-3 3"/>',
    settings: '<circle cx="12" cy="12" r="3.1"/><path d="M12 3.6v2.3M12 18.1v2.3M5.4 7.8l2 1.1M16.6 15.1l2 1.1M5.4 16.2l2-1.1M16.6 8.9l2-1.1"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2m0 15v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2.5 12h2m15 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    moon: '<path d="M20 15.1A8.2 8.2 0 0 1 8.9 4a8.5 8.5 0 1 0 11.1 11.1Z"/>',
    swap: '<path d="M8 4.6v13m0 0-3-3m3 3 3-3M16 19.4v-13m0 0-3 3m3-3 3 3"/>',
};

const props = defineProps({
    name: { type: String, required: true },
    // 20px es el tamaño de cuerpo; 24 para barras de navegación, 16 para
    // texto pequeño y 28+ para los íconos de encabezado.
    size: { type: [Number, String], default: 20 },
    stroke: { type: [Number, String], default: 2 },
    // `filled` solo tiene sentido en los íconos que funcionan como indicador
    // (estrella de calificación, corazón de favorito).
    filled: { type: Boolean, default: false },
});

const markup = computed(() => ICONS[props.name] ?? ICONS.info);
const px = computed(() => (typeof props.size === 'number' ? `${props.size}px` : props.size));
</script>

<template>
    <svg
        class="app-icon"
        viewBox="0 0 24 24"
        :style="{ width: px, height: px }"
        :stroke-width="stroke"
        :class="{ filled }"
        aria-hidden="true"
        focusable="false"
        v-html="markup"
    />
</template>

<style scoped>
.app-icon {
    flex: 0 0 auto;
    fill: none;
    stroke: currentColor;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.app-icon.filled { fill: currentColor; stroke: currentColor; }
</style>
