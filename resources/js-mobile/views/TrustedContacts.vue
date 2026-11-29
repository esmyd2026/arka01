<script setup>
import { computed, ref, onMounted } from 'vue';
import { fetchTrustedContacts, addTrustedContact, deleteTrustedContact } from '../services/trustedContacts';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Contactos de confianza: a quién avisamos si se activa la alerta de emergencia
// durante un viaje.
//
// Cambio importante: la alerta se manda por correo, así que un contacto sin
// correo cargado no recibe nada. Antes eso no se decía en ninguna parte y la
// persona quedaba con una falsa sensación de seguridad; ahora cada contacto sin
// correo aparece marcado y la pantalla avisa cuando ninguno puede ser notificado.
const user = ref(null);
const loading = ref(true);
const error = ref(null);
const contacts = ref([]);

const formOpen = ref(false);
const form = ref({ name: '', phone: '', email: '', relationship_label: '' });
const saving = ref(false);
const formError = ref(null);
const contactToRemove = ref(null);
const deletingId = ref(null);

const notifiableCount = computed(() => contacts.value.filter((contact) => contact.email).length);

async function load() {
    loading.value = true;
    try {
        contacts.value = await fetchTrustedContacts();
    } catch (e) {
        error.value = e.message || 'No se pudieron cargar tus contactos.';
    } finally {
        loading.value = false;
    }
}

onMounted(async () => {
    user.value = await getStoredUser();
    await load();
});

function openForm() {
    form.value = { name: '', phone: '', email: '', relationship_label: '' };
    formError.value = null;
    formOpen.value = true;
}

async function save() {
    saving.value = true;
    formError.value = null;
    try {
        const contact = await addTrustedContact(form.value);
        contacts.value = [contact, ...contacts.value];
        formOpen.value = false;
        successFeedback();
        notify.success('Contacto agregado.');
    } catch (e) {
        formError.value = e.message || 'No se pudo agregar el contacto.';
    } finally {
        saving.value = false;
    }
}

async function confirmRemove() {
    const contact = contactToRemove.value;
    if (!contact) return;

    deletingId.value = contact.id;
    try {
        await deleteTrustedContact(contact.id);
        contacts.value = contacts.value.filter((item) => item.id !== contact.id);
        contactToRemove.value = null;
        notify.info('Contacto eliminado.');
    } catch (e) {
        notify.error(e.message || 'No se pudo eliminar el contacto.');
    } finally {
        deletingId.value = null;
    }
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Contactos de confianza"
        subtitle="A quién avisamos en una emergencia"
        back
    >
        <template #header-action>
            <button type="button" class="head-action" aria-label="Agregar contacto" @click="openForm">
                <AppIcon name="plus" :size="19" />
            </button>
        </template>

        <main class="mobile-page contacts">
            <!-- Cómo funciona, antes de la lista: es el contexto que hace que
                 valga la pena completar esta pantalla. -->
            <section class="explain">
                <span class="explain__icon"><AppIcon name="siren" :size="20" /></span>
                <p class="ui-dim">
                    Si activas la alerta de emergencia durante un viaje, les mandamos un correo con tu ubicación y los
                    datos del conductor.
                </p>
            </section>

            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 4.5rem" />
                <span class="ui-skeleton" style="height: 4.5rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else>
                <!-- Aviso cuando la alerta no tendría a quién escribirle. -->
                <p v-if="contacts.length && !notifiableCount" class="warn">
                    <AppIcon name="alert" :size="15" />
                    Ninguno de tus contactos tiene correo cargado, así que la alerta no podría avisarles. Agrega un
                    correo a alguno.
                </p>

                <section v-if="!contacts.length" class="empty">
                    <span class="empty__icon"><AppIcon name="shield" :size="26" /></span>
                    <h2 class="ui-section-title">Todavía no agregaste a nadie</h2>
                    <p class="ui-dim">
                        Suma al menos una persona con correo para que el botón de emergencia tenga a quién avisar.
                    </p>
                    <AppButton icon="plus" @click="openForm">Agregar un contacto</AppButton>
                </section>

                <article v-for="contact in contacts" :key="contact.id" class="contact">
                    <AppAvatar :name="contact.name" :size="42" />
                    <div class="contact__copy">
                        <strong class="ui-clamp-1">{{ contact.name }}</strong>
                        <small v-if="contact.relationship_label" class="contact__relation">{{ contact.relationship_label }}</small>
                        <small class="ui-clamp-1 ui-num">{{ [contact.phone, contact.email].filter(Boolean).join(' · ') || 'Sin datos de contacto' }}</small>
                        <small v-if="!contact.email" class="contact__nomail">
                            <AppIcon name="alert" :size="11" /> Sin correo: no recibirá la alerta
                        </small>
                    </div>
                    <button
                        type="button"
                        class="contact__remove"
                        :aria-label="`Quitar a ${contact.name}`"
                        @click="contactToRemove = contact"
                    >
                        <AppIcon name="trash" :size="17" />
                    </button>
                </article>

                <AppButton v-if="contacts.length" variant="secondary" block icon="plus" @click="openForm">
                    Agregar otro contacto
                </AppButton>
            </template>
        </main>

        <!-- ============ Nuevo contacto ============ -->
        <AppSheet :open="formOpen" eyebrow="Seguridad" title="Nuevo contacto" @close="formOpen = false">
            <div class="form">
                <label class="mobile-field">
                    <span>Nombre</span>
                    <input v-model="form.name" class="mobile-input" type="text" placeholder="Nombre y apellido">
                </label>

                <label class="mobile-field">
                    <span>Correo</span>
                    <input v-model="form.email" class="mobile-input" type="email" autocapitalize="none" placeholder="correo@ejemplo.com">
                    <small class="field-hint">Es el canal por el que llega la alerta: sin correo no le avisamos.</small>
                </label>

                <label class="mobile-field">
                    <span>Teléfono</span>
                    <input v-model="form.phone" class="mobile-input" type="tel" inputmode="numeric" placeholder="Opcional">
                </label>

                <label class="mobile-field">
                    <span>Relación</span>
                    <input v-model="form.relationship_label" class="mobile-input" type="text" placeholder="Mamá, pareja, hermano…">
                </label>

                <p v-if="formError" class="mobile-alert">{{ formError }}</p>
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" :disabled="!form.name" @click="save">
                    Guardar contacto
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Quitar contacto ============ -->
        <AppSheet
            :open="Boolean(contactToRemove)"
            eyebrow="Confirmar"
            :title="`¿Quitar a ${contactToRemove?.name}?`"
            @close="contactToRemove = null"
        >
            <p class="ui-dim">Dejará de recibir tus alertas de emergencia. Puedes volver a agregarlo cuando quieras.</p>

            <template #footer>
                <div class="confirm-actions">
                    <AppButton variant="ghost" @click="contactToRemove = null">Cancelar</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="deletingId === contactToRemove?.id"
                        @click="confirmRemove"
                    >
                        Quitar
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 4.5rem" />
        <span class="ui-skeleton" style="height: 4.5rem" />
    </main>
</template>

<style scoped>
.contacts { display: grid; gap: var(--sp-3); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.head-action {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}

.explain {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
    border-radius: var(--r-xl);
    background: var(--arka-card-strong);
}
.explain__icon {
    width: 2.5rem;
    height: 2.5rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-danger-soft);
    color: var(--arka-danger);
}

.warn {
    margin: 0;
    padding: .7rem .8rem;
    display: flex;
    align-items: flex-start;
    gap: .4rem;
    border-radius: var(--r-md);
    background: var(--arka-warning-soft);
    color: var(--arka-text);
    font-size: var(--fs-xs);
    line-height: 1.45;
}
.warn :deep(.app-icon) { margin-top: .1rem; color: var(--arka-warning); }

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
.empty p { max-width: 22rem; margin-bottom: var(--sp-2); }

.contact {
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
.contact__copy { min-width: 0; display: grid; gap: .15rem; }
.contact__copy strong { font-size: var(--fs-body); font-weight: 750; }
.contact__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.contact__relation { color: var(--arka-primary) !important; font-weight: 700; }
.contact__nomail { display: inline-flex; align-items: center; gap: .25rem; color: var(--arka-warning) !important; font-weight: 650; }

.contact__remove {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--arka-faint);
}
.contact__remove:active { background: var(--arka-danger-soft); color: var(--arka-danger); }

.form { display: grid; gap: var(--sp-3); padding-top: .2rem; }
.field-hint { color: var(--arka-faint); font-size: var(--fs-xs); line-height: 1.4; }
.confirm-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }
</style>
