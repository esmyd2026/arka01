<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchCities, updateProfile, updatePassword } from '../services/profile';
import { getStoredUser, fetchCurrentUser, logout, deleteAccount, getCountries } from '../services/auth';
import MobileShell from '../components/MobileShell.vue';
import { filterPhoneInput } from '../utils/phone';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppAvatar from '../components/ui/AppAvatar.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Mi cuenta. Antes era una sola página con dos bloques <details> que, al
// abrirlos, metían un formulario completo en medio del listado de accesos. Acá
// los accesos son una lista limpia y cada formulario vive en su propia hoja: se
// entra, se guarda y se vuelve, sin perder de vista dónde estabas.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const saving = ref(false);

const editOpen = ref(false);
const passwordOpen = ref(false);
const deleteOpen = ref(false);

const deletePassword = ref('');
const deleteError = ref(null);
const deleting = ref(false);

const currentPassword = ref('');
const newPassword = ref('');
const passwordConfirmation = ref('');
const passwordSaving = ref(false);
const passwordError = ref('');

const name = ref('');
const lastName = ref('');
const birthDate = ref('');
const email = ref('');
const cityId = ref('');
const cities = ref([]);

// Cambiar el teléfono es opcional y dispara re-verificación por WhatsApp (ver
// App\Services\Profile\ProfileUpdater::update()) — se deja aparte del resto de
// los datos, en blanco por defecto, para no reenviar sin querer el mismo número
// y disparar una verificación innecesaria.
const countryCode = ref('+593');
const phoneLocal = ref('');
// Catálogo de países administrable desde /admin/paises (pedido explícito del
// usuario: "arka01 debe funcionar en cualquier país").
const countryCodes = ref(['+593']);

const avatarFile = ref(null);
const avatarPreview = ref(null);

const roleLabel = computed(() => ({
    conductor: 'Conductor',
    cooperativa: 'Cooperativa',
}[user.value?.role] ?? 'Pasajero'));

const fullName = computed(() => [user.value?.name, user.value?.last_name].filter(Boolean).join(' '));

// Accesos de la cuenta, filtrados por rol: mostrar "Perfil de conductor" a un
// pasajero solo agrega ruido a una lista que se recorre con el pulgar.
const links = computed(() => [
    { key: 'share', label: 'Compartir mi perfil', copy: 'Envía tu perfil público y tu reputación', icon: 'upload', action: shareProfile },
    ...(user.value?.role === 'conductor' ? [
        { key: 'driver-profile', label: 'Perfil de conductor', copy: 'Vehículo, tarifa y documentos', icon: 'id-card', to: 'driver-profile' },
        { key: 'driver-stats', label: 'Mis indicadores', copy: 'Ganancias, medallas e historial', icon: 'award', to: 'driver-stats' },
        { key: 'driver-clients', label: 'Mis clientes', copy: 'Invitaciones y cartera de confianza', icon: 'users', to: 'driver-clients' },
    ] : []),
    { key: 'plan', label: 'Mi plan', copy: 'Beneficios y límites de tu cuenta', icon: 'crown', to: 'plan' },
    { key: 'trusted', label: 'Contactos de confianza', copy: 'Configura las alertas de seguridad', icon: 'shield', to: 'trusted-contacts' },
    { key: 'coupons', label: 'Cupones y beneficios', copy: 'Revisa tus promociones', icon: 'ticket', to: 'coupons' },
    { key: 'support', label: 'Ayuda y soporte', copy: 'Escríbenos si necesitas asistencia', icon: 'headset', to: 'support' },
]);

function onAvatarChange(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    avatarFile.value = file;
    avatarPreview.value = URL.createObjectURL(file);
}

onMounted(async () => {
    user.value = await getStoredUser();
    name.value = user.value?.name || '';
    lastName.value = user.value?.last_name || '';
    email.value = user.value?.email || '';
    birthDate.value = user.value?.birth_date || '';
    cityId.value = user.value?.city_id || '';

    try {
        cities.value = await fetchCities();
    } catch {
        // Sin bloquear el resto del formulario si el catálogo falla.
    } finally {
        loading.value = false;
    }

    const countries = await getCountries();
    if (countries.length) {
        countryCodes.value = countries.map((country) => country.phone_prefix);
        const currentCountry = [...countries]
            .sort((a, b) => b.phone_prefix.length - a.phone_prefix.length)
            .find((country) => user.value?.phone?.startsWith(country.phone_prefix));
        countryCode.value = (currentCountry ?? countries.find((country) => country.is_default) ?? countries[0]).phone_prefix;
    }
});

async function save() {
    saving.value = true;
    error.value = null;
    try {
        await updateProfile({
            name: name.value,
            last_name: lastName.value,
            birth_date: birthDate.value,
            email: email.value,
            city_id: cityId.value,
            country_code: phoneLocal.value ? countryCode.value : null,
            phone_local: phoneLocal.value,
        }, avatarFile.value);

        user.value = await fetchCurrentUser();
        avatarFile.value = null;
        avatarPreview.value = null;
        phoneLocal.value = '';
        editOpen.value = false;
        successFeedback();
        notify.success('Perfil actualizado.');
    } catch (e) {
        error.value = e.message || 'No se pudo actualizar el perfil.';
        notify.error(error.value);
    } finally {
        saving.value = false;
    }
}

async function savePassword() {
    passwordSaving.value = true;
    passwordError.value = '';
    try {
        await updatePassword({
            current_password: currentPassword.value,
            password: newPassword.value,
            password_confirmation: passwordConfirmation.value,
        });
        currentPassword.value = '';
        newPassword.value = '';
        passwordConfirmation.value = '';
        passwordOpen.value = false;
        notify.success('Contraseña actualizada.');
    } catch (e) {
        passwordError.value = e.message;
    } finally {
        passwordSaving.value = false;
    }
}

async function doLogout() {
    await logout();
    router.replace({ name: 'login' });
}

async function confirmDelete() {
    deleting.value = true;
    deleteError.value = null;
    try {
        const message = await deleteAccount(deletePassword.value);
        if (message) {
            deleteError.value = message;
            return;
        }
        router.replace({ name: 'login' });
    } catch (e) {
        deleteError.value = e.message || 'No se pudo eliminar la cuenta.';
    } finally {
        deleting.value = false;
    }
}

async function shareProfile() {
    const url = user.value?.public_profile_url;
    if (!url) return;

    if (navigator.share) {
        await navigator.share({ title: `Perfil de ${user.value.name}`, text: 'Este es mi perfil en Arka01.', url });
        return;
    }

    await navigator.clipboard?.writeText(url);
    notify.success('Enlace del perfil copiado.');
}

function openLink(link) {
    if (link.action) return link.action();
    router.push({ name: link.to });
}
</script>

<template>
    <MobileShell v-if="user" :role="user.role" :user-name="user.name" title="Mi cuenta">
        <main class="mobile-page profile">
            <!-- Identidad: foto, nombre y rol. La foto se cambia tocándola. -->
            <section class="identity">
                <label class="identity__avatar">
                    <img v-if="avatarPreview || user.avatar_url" :src="avatarPreview || user.avatar_url" alt="">
                    <AppAvatar v-else :name="fullName" :size="76" />
                    <span class="identity__camera"><AppIcon name="camera" :size="15" /></span>
                    <input type="file" accept="image/*" @change="onAvatarChange">
                </label>

                <div class="identity__copy">
                    <span class="ui-pill">{{ roleLabel }}</span>
                    <h1 class="ui-title ui-clamp-2">{{ fullName || 'Tu cuenta' }}</h1>
                    <p class="ui-dim ui-clamp-1">{{ user.email || user.phone || 'Cuenta Arka01' }}</p>
                </div>
            </section>

            <div v-if="avatarFile" class="avatar-pending">
                <p class="ui-dim">Tienes una foto nueva sin guardar.</p>
                <AppButton size="sm" :loading="saving" @click="save">Guardar foto</AppButton>
            </div>

            <!-- Accesos de la cuenta -->
            <section class="links">
                <button v-for="link in links" :key="link.key" type="button" class="link" @click="openLink(link)">
                    <span class="link__icon"><AppIcon :name="link.icon" :size="18" /></span>
                    <span class="link__copy">
                        <strong>{{ link.label }}</strong>
                        <small>{{ link.copy }}</small>
                    </span>
                    <AppIcon name="chevron-right" :size="18" class="link__arrow" />
                </button>
            </section>

            <!-- Ajustes de la cuenta -->
            <section class="links">
                <button type="button" class="link" @click="editOpen = true">
                    <span class="link__icon"><AppIcon name="edit" :size="18" /></span>
                    <span class="link__copy">
                        <strong>Datos personales</strong>
                        <small>Nombre, correo, ciudad y teléfono</small>
                    </span>
                    <AppIcon name="chevron-right" :size="18" class="link__arrow" />
                </button>
                <button type="button" class="link" @click="passwordOpen = true">
                    <span class="link__icon"><AppIcon name="lock" :size="18" /></span>
                    <span class="link__copy">
                        <strong>Contraseña</strong>
                        <small>Cámbiala cuando quieras</small>
                    </span>
                    <AppIcon name="chevron-right" :size="18" class="link__arrow" />
                </button>
            </section>

            <!-- Sesión. Cerrar sesión es un botón; borrar la cuenta, un enlace
                 discreto: son dos acciones de peso muy distinto. -->
            <section class="session">
                <AppButton variant="secondary" block icon="logout" @click="doLogout">Cerrar sesión</AppButton>
                <button type="button" class="danger-link" @click="deleteOpen = true">Eliminar mi cuenta</button>
            </section>
        </main>

        <!-- ============ Datos personales ============ -->
        <AppSheet :open="editOpen" eyebrow="Cuenta" title="Datos personales" @close="editOpen = false">
            <form id="profile-form" class="form" @submit.prevent="save">
                <div class="two-cols">
                    <label class="mobile-field">
                        <span>Nombre</span>
                        <input v-model="name" class="mobile-input" required>
                    </label>
                    <label class="mobile-field">
                        <span>Apellido</span>
                        <input v-model="lastName" class="mobile-input">
                    </label>
                </div>

                <label class="mobile-field">
                    <span>Correo electrónico</span>
                    <input v-model="email" class="mobile-input" type="email" autocapitalize="none" required>
                </label>

                <label class="mobile-field">
                    <span>Fecha de nacimiento</span>
                    <input v-model="birthDate" class="mobile-input" type="date">
                </label>

                <label class="mobile-field">
                    <span>Ciudad</span>
                    <select v-model="cityId" class="mobile-input">
                        <option value="">Sin especificar</option>
                        <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                    </select>
                </label>

                <fieldset class="phone-block">
                    <legend class="ui-label">Cambiar teléfono (opcional)</legend>
                    <p class="ui-dim">
                        Déjalo en blanco si no quieres cambiarlo. Un número nuevo pide verificación por WhatsApp.
                    </p>
                    <div class="phone-row">
                        <select v-model="countryCode" class="mobile-input phone-row__code" aria-label="Código de país">
                            <option v-for="code in countryCodes" :key="code" :value="code">{{ code }}</option>
                        </select>
                        <input
                            v-model="phoneLocal"
                            class="mobile-input"
                            inputmode="numeric"
                            placeholder="Nuevo número"
                            maxlength="15"
                            @input="phoneLocal = filterPhoneInput($event)"
                        >
                    </div>
                </fieldset>

                <p v-if="error" class="mobile-alert">{{ error }}</p>
            </form>

            <template #footer>
                <AppButton type="submit" form="profile-form" size="lg" block :loading="saving">Guardar cambios</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Contraseña ============ -->
        <AppSheet :open="passwordOpen" eyebrow="Seguridad" title="Cambiar contraseña" @close="passwordOpen = false">
            <form id="password-form" class="form" @submit.prevent="savePassword">
                <label class="mobile-field">
                    <span>Contraseña actual</span>
                    <input v-model="currentPassword" class="mobile-input" type="password" autocomplete="current-password">
                </label>
                <label class="mobile-field">
                    <span>Nueva contraseña</span>
                    <input v-model="newPassword" class="mobile-input" type="password" autocomplete="new-password" required>
                </label>
                <label class="mobile-field">
                    <span>Repetir la nueva contraseña</span>
                    <input v-model="passwordConfirmation" class="mobile-input" type="password" autocomplete="new-password" required>
                </label>
                <p v-if="passwordError" class="mobile-alert">{{ passwordError }}</p>
            </form>

            <template #footer>
                <AppButton
                    type="submit"
                    form="password-form"
                    size="lg"
                    block
                    :loading="passwordSaving"
                    :disabled="!newPassword || newPassword !== passwordConfirmation"
                >
                    Actualizar contraseña
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Eliminar cuenta ============ -->
        <AppSheet :open="deleteOpen" eyebrow="Cuidado" title="Eliminar la cuenta" @close="deleteOpen = false">
            <p class="ui-dim">
                Esta acción es permanente: se borran tu historial, tus flotas y tus datos. Escribe tu contraseña
                para confirmar.
            </p>
            <label class="mobile-field delete-field">
                <span>Contraseña</span>
                <input v-model="deletePassword" class="mobile-input" type="password" autocomplete="current-password">
            </label>
            <p v-if="deleteError" class="mobile-alert">{{ deleteError }}</p>

            <template #footer>
                <div class="delete-actions">
                    <AppButton variant="ghost" @click="deleteOpen = false">Cancelar</AppButton>
                    <AppButton
                        variant="danger"
                        size="lg"
                        block
                        :loading="deleting"
                        :disabled="!deletePassword"
                        @click="confirmDelete"
                    >
                        Eliminar definitivamente
                    </AppButton>
                </div>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else-if="loading" class="boot">
        <span class="ui-skeleton" style="height: 5rem" />
        <span class="ui-skeleton" style="height: 14rem" />
    </main>
</template>

<style scoped>
.profile { display: grid; gap: var(--sp-4); align-content: start; }

.identity { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--sp-4); }

.identity__avatar {
    position: relative;
    width: 4.75rem;
    height: 4.75rem;
    display: grid;
    place-items: center;
    cursor: pointer;
}
.identity__avatar img { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; }
.identity__avatar input { display: none; }

/* Ícono de cámara encima del avatar: deja claro que la foto se puede cambiar
   sin necesidad del texto "toca la foto para cambiarla". */
.identity__camera {
    position: absolute;
    right: -.1rem;
    bottom: -.1rem;
    width: 1.75rem;
    height: 1.75rem;
    display: grid;
    place-items: center;
    border: 2px solid var(--arka-bg);
    border-radius: 50%;
    background: var(--arka-primary);
    color: var(--arka-on-primary);
}

.identity__copy { min-width: 0; display: grid; gap: .25rem; justify-items: start; }

.avatar-pending {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-lg);
    background: var(--arka-primary-soft);
}
.avatar-pending p { margin: 0; }

.links {
    display: grid;
    gap: .1rem;
    padding: .25rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

.link {
    width: 100%;
    min-height: 3.6rem;
    padding: .55rem .6rem;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 0;
    border-radius: var(--r-md);
    background: transparent;
    color: var(--arka-text);
    text-align: left;
    transition: background var(--t-fast) linear;
}
.link:active { background: var(--arka-primary-soft); }

.link__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.link__copy { min-width: 0; display: grid; gap: .1rem; }
.link__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.link__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }
.link__arrow { color: var(--arka-faint); }

.session { display: grid; gap: var(--sp-2); justify-items: center; }
.session > :first-child { width: 100%; }
.danger-link {
    padding: .6rem;
    border: 0;
    background: transparent;
    color: var(--arka-danger);
    font-size: var(--fs-sm);
    font-weight: 650;
}

.form { display: grid; gap: var(--sp-3); }
.two-cols { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }

.phone-block { margin: 0; padding: var(--sp-3) 0 0; border: 0; border-top: 1px solid var(--arka-border); display: grid; gap: var(--sp-2); }
.phone-block legend { padding: 0; }
.phone-row { display: grid; grid-template-columns: 6rem minmax(0, 1fr); gap: var(--sp-2); }
.phone-row__code { padding-inline: .6rem; font-variant-numeric: tabular-nums; }

.delete-field { margin-top: var(--sp-3); }
.delete-actions { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2); align-items: center; }

.boot { padding: var(--sp-4); display: grid; gap: var(--sp-3); align-content: start; }
</style>
