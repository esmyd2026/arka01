<script setup>
import { computed, ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchCooperativeInvitations, respondCooperativeInvitation } from '../services/cooperatives';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import { notify, successFeedback } from '../services/feedback';

// Cooperativas del conductor: invitaciones por responder y vínculos activos.
//
// Antes todo iba en una sola lista donde el estado era una etiqueta de color en
// la esquina: una invitación pendiente (que requiere decidir) se veía casi igual
// que una afiliación activa. Ahora las pendientes van arriba, en su propio
// bloque y con las dos acciones a la vista.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const memberships = ref([]);
const workingId = ref(null);

const STATUS_META = {
    pending: { label: 'Pendiente', tone: 'ui-pill--warn' },
    accepted: { label: 'Afiliado', tone: '' },
    suspended: { label: 'Suspendido', tone: 'ui-pill--danger' },
};

const pending = computed(() => memberships.value.filter((item) => item.status === 'pending'));
const active = computed(() => memberships.value.filter((item) => item.status !== 'pending'));

async function load() {
    loading.value = true;
    try {
        memberships.value = await fetchCooperativeInvitations();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar las invitaciones.';
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role !== 'conductor') {
        router.replace({ name: 'home' });
        return;
    }
    await load();
});

async function respond(membership, decision) {
    workingId.value = membership.id;
    error.value = null;
    try {
        await respondCooperativeInvitation(membership.id, decision);
        if (decision === 'accept') successFeedback();
        notify.success(decision === 'accept' ? 'Te afiliaste a la cooperativa.' : 'Invitación rechazada.');
        await load();
    } catch (e) {
        error.value = e.message || 'No se pudo responder la invitación.';
        notify.error(error.value);
    } finally {
        workingId.value = null;
    }
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Cooperativas"
        :subtitle="pending.length ? `${pending.length} invitación(es) por responder` : 'Tus vínculos con cooperativas'"
        back
    >
        <main class="mobile-page coops">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 6rem" />
                <span class="ui-skeleton" style="height: 6rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <section v-else-if="!memberships.length" class="empty">
                <span class="empty__icon"><AppIcon name="building" :size="26" /></span>
                <h2 class="ui-section-title">Sin cooperativas</h2>
                <p class="ui-dim">
                    No tienes invitaciones ni afiliaciones. Cuando una cooperativa te invite, la vas a ver acá para
                    aceptar o rechazar.
                </p>
            </section>

            <template v-else>
                <!-- Pendientes: lo único que pide una decisión. -->
                <section v-if="pending.length" class="group">
                    <h2 class="ui-label">Te invitaron a unirte</h2>
                    <article v-for="membership in pending" :key="membership.id" class="coop coop--pending">
                        <header class="coop__head">
                            <AppAvatar
                                :name="membership.cooperative?.name || 'Cooperativa'"
                                :photo="membership.cooperative?.logo_url || ''"
                                :size="44"
                            />
                            <div class="coop__copy">
                                <strong class="ui-clamp-1">{{ membership.cooperative?.name }}</strong>
                                <small class="ui-clamp-1">{{ membership.cooperative?.city?.name || 'Sin ciudad registrada' }}</small>
                            </div>
                        </header>
                        <div class="coop__actions">
                            <AppButton
                                size="sm"
                                icon="check"
                                :loading="workingId === membership.id"
                                @click="respond(membership, 'accept')"
                            >
                                Aceptar
                            </AppButton>
                            <AppButton
                                variant="ghost"
                                size="sm"
                                :loading="workingId === membership.id"
                                @click="respond(membership, 'reject')"
                            >
                                Rechazar
                            </AppButton>
                        </div>
                    </article>
                </section>

                <!-- Afiliaciones actuales -->
                <section v-if="active.length" class="group">
                    <h2 class="ui-label">Mis cooperativas</h2>
                    <article v-for="membership in active" :key="membership.id" class="coop">
                        <AppAvatar
                            :name="membership.cooperative?.name || 'Cooperativa'"
                            :photo="membership.cooperative?.logo_url || ''"
                            :size="44"
                        />
                        <div class="coop__copy">
                            <strong class="ui-clamp-1">{{ membership.cooperative?.name }}</strong>
                            <small class="ui-clamp-1">{{ membership.cooperative?.city?.name || 'Sin ciudad registrada' }}</small>
                        </div>
                        <span class="ui-pill" :class="STATUS_META[membership.status]?.tone">
                            {{ STATUS_META[membership.status]?.label || membership.status }}
                        </span>
                    </article>
                </section>
            </template>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 6rem" />
        <span class="ui-skeleton" style="height: 6rem" />
    </main>
</template>

<style scoped>
.coops { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.empty { padding: var(--sp-6) var(--sp-4); display: grid; justify-items: center; gap: var(--sp-2); text-align: center; }
.empty__icon {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.empty p { max-width: 22rem; }

.group { display: grid; gap: var(--sp-2); }

.coop {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

/* Pendiente: ocupa dos filas (datos + acciones) y lleva el borde de marca. */
.coop--pending {
    grid-template-columns: 1fr;
    gap: var(--sp-3);
    border: 1.5px solid var(--arka-primary-ring);
    background: var(--arka-status-panel);
}
.coop__head { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-3); }
.coop__copy { min-width: 0; display: grid; gap: .1rem; }
.coop__copy strong { font-size: var(--fs-body); font-weight: 750; }
.coop__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.coop__actions { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--sp-2); }
</style>
