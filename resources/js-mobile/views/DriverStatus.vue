<script setup>
import { onMounted, ref } from 'vue';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import DriverOnlineCard from '../components/DriverOnlineCard.vue';
import AppIcon from '../components/ui/AppIcon.vue';

// Disponibilidad del conductor.
//
// Toda la lógica (permisos de ubicación, envío periódico de posición, bloqueos
// del perfil) vive ahora en DriverOnlineCard, que es el mismo control que se ve
// en el inicio: así el conductor no tiene que aprender dos interfaces para lo
// mismo, y no hay dos copias del código que comparte la ubicación.
//
// Esta pantalla queda como el lugar donde además se explica qué implica estar
// conectado, que es información que no cabe en el inicio.
const user = ref(null);

onMounted(async () => {
    user.value = await getStoredUser();
});
</script>

<template>
    <MobileShell
        role="conductor"
        :user-name="user?.name || ''"
        title="Recibir carreras"
        subtitle="Tú decides cuándo apareces disponible"
        back
    >
        <main class="mobile-page status-page">
            <DriverOnlineCard :country="user?.country" />

            <section class="explainer">
                <h2 class="ui-label">Mientras estás conectado</h2>
                <ul>
                    <li>
                        <span><AppIcon name="pin" :size="17" /></span>
                        <p>
                            <strong>Compartes tu ubicación</strong>
                            <small>Se actualiza cada 15 segundos para que las solicitudes cercanas te lleguen primero.</small>
                        </p>
                    </li>
                    <li>
                        <span><AppIcon name="bell" :size="17" /></span>
                        <p>
                            <strong>Recibes solicitudes</strong>
                            <small>De tus clientes de confianza, de tu cooperativa y de la red pública.</small>
                        </p>
                    </li>
                    <li>
                        <span><AppIcon name="shield" :size="17" /></span>
                        <p>
                            <strong>Puedes cortar cuando quieras</strong>
                            <small>Al desconectarte dejamos de actualizar tu posición al instante.</small>
                        </p>
                    </li>
                </ul>
            </section>

            <RouterLink class="ui-card next-row" :to="{ name: 'incoming-rides' }">
                <span class="next-row__icon"><AppIcon name="bell" :size="18" /></span>
                <span class="next-row__copy">
                    <strong>Ver solicitudes</strong>
                    <small>Carreras esperando respuesta</small>
                </span>
                <AppIcon name="chevron-right" :size="18" />
            </RouterLink>
        </main>
    </MobileShell>
</template>

<style scoped>
.status-page { display: grid; gap: var(--sp-4); align-content: start; }

.explainer { display: grid; gap: var(--sp-3); }
.explainer ul { margin: 0; padding: 0; display: grid; gap: var(--sp-3); list-style: none; }
.explainer li { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-3); align-items: start; }
.explainer li > span {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.explainer p { margin: 0; display: grid; gap: .15rem; }
.explainer strong { font-size: var(--fs-sm); font-weight: 700; }
.explainer small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.45; }

.next-row {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    color: var(--arka-text);
    text-decoration: none;
}
.next-row__icon {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.next-row__copy { min-width: 0; display: grid; gap: .1rem; }
.next-row__copy strong { font-size: var(--fs-sm); }
.next-row__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
</style>
