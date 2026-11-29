<script setup>
import { computed, nextTick, ref, onMounted, onBeforeUnmount } from 'vue';
import { fetchSupport, sendSupportMessage } from '../services/support';
import { getStoredUser } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import { notify } from '../services/feedback';

// Soporte: preguntas frecuentes y conversación con el equipo.
//
// Antes el chat usaba el mismo estilo de bloques que el resto del formulario y
// no se distinguía quién había escrito cada mensaje más que por una línea de
// texto. Ahora es un chat de verdad (burbujas, mío a la derecha), con el campo
// de escritura fijo abajo, y las preguntas frecuentes son un acordeón con
// indicador de abierto/cerrado.
const user = ref(null);
const loading = ref(true);
const error = ref(null);

const faqs = ref([]);
const ticket = ref(null);
const messages = ref([]);
const body = ref('');
const sending = ref(false);
const showChat = ref(false);
const openFaq = ref(null);
const chatList = ref(null);

let pollTimer = null;

const ticketMeta = computed(() => {
    if (!ticket.value) return null;
    return ticket.value.status === 'open'
        ? { label: 'Conversación abierta', tone: '' }
        : { label: 'Conversación cerrada', tone: 'ui-pill--muted' };
});

async function load() {
    try {
        const data = await fetchSupport();
        faqs.value = data.faqs;
        ticket.value = data.ticket;
        messages.value = data.messages;
    } catch (e) {
        error.value = e.message || 'No se pudo cargar el centro de ayuda.';
    } finally {
        loading.value = false;
    }
}

// El chat se refresca cada 6 segundos, y solo mientras está abierto: sondear en
// la pantalla de preguntas frecuentes gastaría datos sin que nadie lo mire.
function schedulePoll() {
    clearTimeout(pollTimer);
    if (showChat.value) {
        pollTimer = setTimeout(async () => {
            await load();
            scrollToEnd();
            schedulePoll();
        }, 6000);
    }
}

function scrollToEnd() {
    nextTick(() => {
        if (chatList.value) chatList.value.scrollTop = chatList.value.scrollHeight;
    });
}

onMounted(async () => {
    user.value = await getStoredUser();
    await load();
});

onBeforeUnmount(() => clearTimeout(pollTimer));

function openChat() {
    showChat.value = true;
    schedulePoll();
    scrollToEnd();
}

function closeChat() {
    showChat.value = false;
    clearTimeout(pollTimer);
}

function toggleFaq(index) {
    openFaq.value = openFaq.value === index ? null : index;
}

async function send() {
    if (!body.value.trim()) return;
    sending.value = true;
    error.value = null;
    try {
        await sendSupportMessage(body.value.trim());
        body.value = '';
        await load();
        scrollToEnd();
    } catch (e) {
        error.value = e.message || 'No se pudo enviar el mensaje.';
        notify.error(error.value);
    } finally {
        sending.value = false;
    }
}

function formatTime(iso) {
    return new Date(iso).toLocaleString('es-EC', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        :title="showChat ? 'Soporte Arka01' : 'Ayuda y soporte'"
        :subtitle="showChat ? ticketMeta?.label : 'Resuelve dudas o escríbenos'"
        back
    >
        <main class="mobile-page support">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 3.5rem" />
                <span class="ui-skeleton" style="height: 3.5rem" />
                <span class="ui-skeleton" style="height: 3.5rem" />
            </div>

            <p v-else-if="error && !showChat" class="mobile-alert">{{ error }}</p>

            <!-- ============ Preguntas frecuentes ============ -->
            <template v-else-if="!showChat">
                <section v-if="faqs.length" class="faqs">
                    <h2 class="ui-label">Preguntas frecuentes</h2>
                    <article v-for="(faq, index) in faqs" :key="index" class="faq" :class="{ open: openFaq === index }">
                        <button type="button" class="faq__head" :aria-expanded="openFaq === index" @click="toggleFaq(index)">
                            <span>{{ faq.question }}</span>
                            <AppIcon :name="openFaq === index ? 'chevron-up' : 'chevron-down'" :size="18" />
                        </button>
                        <p v-if="openFaq === index" class="faq__body">{{ faq.answer }}</p>
                    </article>
                </section>

                <section class="contact">
                    <span class="contact__icon"><AppIcon name="headset" :size="22" /></span>
                    <div class="contact__copy">
                        <strong>¿No encontraste tu respuesta?</strong>
                        <small>Escríbenos y te contesta una persona del equipo.</small>
                    </div>
                </section>

                <AppButton size="lg" block icon="chat" @click="openChat">
                    {{ ticket ? 'Continuar mi conversación' : 'Escribir a soporte' }}
                </AppButton>
            </template>

            <!-- ============ Conversación ============ -->
            <template v-else>
                <button type="button" class="back-faqs" @click="closeChat">
                    <AppIcon name="chevron-left" :size="16" /> Preguntas frecuentes
                </button>

                <div ref="chatList" class="chat ui-scroll">
                    <p v-if="!messages.length" class="chat__empty">
                        Todavía no hay mensajes. Cuéntanos tu consulta y te respondemos por acá.
                    </p>

                    <div
                        v-for="message in messages"
                        :key="message.id"
                        class="bubble"
                        :class="{ mine: !message.sender_is_admin }"
                    >
                        <span class="bubble__who">
                            {{ message.sender_is_admin ? 'Soporte Arka01' : 'Tú' }} · {{ formatTime(message.created_at) }}
                        </span>
                        <p>{{ message.body }}</p>
                    </div>
                </div>

                <p v-if="error" class="mobile-alert">{{ error }}</p>

                <form class="send" @submit.prevent="send">
                    <input v-model="body" class="mobile-input" placeholder="Escribe tu mensaje…" enterkeyhint="send">
                    <button type="submit" class="send__btn" :disabled="sending || !body.trim()" aria-label="Enviar">
                        <span v-if="sending" class="mobile-spinner" />
                        <AppIcon v-else name="send" :size="20" />
                    </button>
                </form>
            </template>
        </main>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 3.5rem" />
        <span class="ui-skeleton" style="height: 3.5rem" />
    </main>
</template>

<style scoped>
.support { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-2); }

.faqs { display: grid; gap: var(--sp-2); }

.faq {
    overflow: hidden;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-lg);
    background: var(--arka-card);
    transition: border-color var(--t-fast) linear;
}
.faq.open { border-color: var(--arka-primary-ring); }

.faq__head {
    width: 100%;
    min-height: 3.25rem;
    padding: .7rem .85rem;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 0;
    background: transparent;
    color: var(--arka-text);
    font-size: var(--fs-sm);
    font-weight: 650;
    text-align: left;
    line-height: 1.4;
}
.faq.open .faq__head { color: var(--arka-primary); }
.faq__body {
    margin: 0;
    padding: 0 .85rem .85rem;
    color: var(--arka-muted);
    font-size: var(--fs-sm);
    line-height: 1.55;
}

.contact {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--sp-3);
    border-radius: var(--r-xl);
    background: var(--arka-card-strong);
}
.contact__icon {
    width: 2.75rem;
    height: 2.75rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.contact__copy { min-width: 0; display: grid; gap: .1rem; }
.contact__copy strong { font-size: var(--fs-sm); }
.contact__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.4; }

.back-faqs {
    justify-self: start;
    padding: .3rem .5rem .3rem 0;
    display: inline-flex;
    align-items: center;
    gap: .2rem;
    border: 0;
    background: transparent;
    color: var(--arka-primary);
    font-size: var(--fs-sm);
    font-weight: 700;
}

.chat { max-height: 58dvh; display: grid; gap: var(--sp-3); align-content: start; }
.chat__empty { margin: var(--sp-6) 0; color: var(--arka-muted); font-size: var(--fs-sm); text-align: center; }

.bubble { max-width: 88%; justify-self: start; display: grid; gap: .25rem; }
.bubble__who { color: var(--arka-faint); font-size: var(--fs-micro); font-weight: 650; }
.bubble p {
    margin: 0;
    padding: .6rem .8rem;
    border-radius: var(--r-lg) var(--r-lg) var(--r-lg) .3rem;
    background: var(--arka-surface);
    color: var(--arka-text);
    font-size: var(--fs-sm);
    line-height: 1.45;
}

/* Mis mensajes a la derecha y en color de marca: la convención de cualquier
   app de mensajería, así no hace falta leer el nombre del remitente. */
.bubble.mine { justify-self: end; justify-items: end; }
.bubble.mine p {
    border-radius: var(--r-lg) var(--r-lg) .3rem var(--r-lg);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
}

/* El campo de escritura queda pegado abajo mientras el historial scrollea. */
.send {
    position: sticky;
    bottom: 0;
    padding: var(--sp-2) 0 calc(var(--sp-2) + env(safe-area-inset-bottom));
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: var(--sp-2);
    background: var(--arka-bg);
}
.send__btn {
    width: 3.25rem;
    height: 3.25rem;
    display: grid;
    place-items: center;
    border: 0;
    border-radius: var(--r-md);
    background: var(--arka-primary);
    color: var(--arka-on-primary);
}
.send__btn:disabled { opacity: .45; }
</style>
