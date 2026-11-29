<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { fetchDriverProfile, updateDriverProfile, updateCoverageSectors } from '../services/driverProfile';
import { fetchCities } from '../services/profile';
import { getStoredUser, getCountries } from '../services/auth';
import { formatCurrency } from '../utils/currency';
import MobileShell from '../components/MobileShell.vue';
import { filterPhoneInput } from '../utils/phone';
import AppIcon from '../components/ui/AppIcon.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppSheet from '../components/ui/AppSheet.vue';
import { notify, successFeedback } from '../services/feedback';

// Perfil de conductor: vehículo, tarifas, zona de trabajo, documentos.
//
// Antes era UN formulario con más de veinte campos, dos pantallas de scroll y
// un solo botón "Guardar cambios" al final. Para corregir la placa había que
// recorrer todo y, si algo fallaba, el error aparecía lejos del campo.
//
// Ahora la pantalla es un índice: cada bloque muestra lo que tiene configurado
// y se edita en su propia hoja, con su propio botón de guardar. El endpoint es
// el mismo y recibe el perfil completo, así que guardar desde una hoja no borra
// lo de las demás.
const router = useRouter();

const user = ref(null);
const loading = ref(true);
const error = ref(null);
const saving = ref(false);

const profile = ref(null);
const vehicleTypes = ref({});
const vehicleAmenities = ref({});

// Qué hoja está abierta: 'vehicle' | 'fares' | 'coverage' | 'payments' | 'documents' | 'phone'
const openSheet = ref(null);

const vehicleMake = ref('');
const vehicleModel = ref('');
const vehicleColor = ref('');
const vehicleType = ref('');
const vehiclePlate = ref('');
const vehicleYear = ref('');
const passengerCapacity = ref('');
const hasTrunk = ref(false);
const amenities = ref([]);

const ratePerKm = ref('');
const minimumFare = ref('');
const maxRequestDistanceKm = ref('');
const acceptsCash = ref(true);
const acceptsTransfer = ref(true);
const hasInsurance = ref(false);
const isPublic = ref(false);
const profilePublic = ref(true);

const money = (value) => formatCurrency(value, user.value?.country);

// "Zona de trabajo" (pedido explícito del usuario: "que los conductores puedan
// indicar la zona de trabajo") — tiene su propio endpoint, aparte del resto del
// perfil, mismo criterio que la web (Driver/Profile.vue::coverageSectorsForm).
const cities = ref([]);
const coverageSectorIds = ref([]);
const coverageSaving = ref(false);
const coverageError = ref(null);
// Pedido explícito del usuario: elegir la ciudad primero y recién ahí ver sus
// sectores, en vez de las 34 ciudades abiertas de una (mismo criterio que la web).
const coverageCityId = ref(null);
const coverageCitySectors = computed(() => cities.value.find((city) => city.id === coverageCityId.value)?.sectors ?? []);

const countryCode = ref('+593');
const phoneLocal = ref('');
// Catálogo de países administrable desde /admin/paises (pedido explícito del
// usuario: "arka01 debe funcionar en cualquier país").
const countryCodes = ref(['+593']);

const documentFiles = ref({ identity_document: null, license_photo: null, police_record: null });
const DOCUMENT_LABELS = {
    identity_document: 'Cédula o documento de identidad',
    license_photo: 'Licencia de conducir',
    police_record: 'Certificado de antecedentes',
};

// --- Resúmenes para el índice ---------------------------------------------
// Cada fila dice qué hay configurado sin tener que abrirla.

const vehicleSummary = computed(() => {
    const parts = [vehicleMake.value, vehicleModel.value].filter(Boolean).join(' ');
    if (!parts && !vehiclePlate.value) return 'Sin completar';
    return [parts, vehiclePlate.value].filter(Boolean).join(' · ');
});

const fareSummary = computed(() => {
    if (!ratePerKm.value) return 'Sin definir';
    const parts = [`${money(ratePerKm.value)} por km`];
    if (minimumFare.value) parts.push(`mínima ${money(minimumFare.value)}`);
    return parts.join(' · ');
});

const coverageSummary = computed(() => {
    const count = coverageSectorIds.value.length;
    if (!count) return 'Sin sectores marcados';
    return `${count} sector${count === 1 ? '' : 'es'} marcado${count === 1 ? '' : 's'}`;
});

const paymentsSummary = computed(() => {
    const parts = [];
    if (acceptsCash.value) parts.push('efectivo');
    if (acceptsTransfer.value) parts.push('transferencia');
    if (!parts.length) return 'Sin métodos de cobro';
    return `Acepta ${parts.join(' y ')}`;
});

const documentsSummary = computed(() => {
    const keys = Object.keys(DOCUMENT_LABELS);
    const uploaded = keys.filter((key) => profile.value?.[`has_${key}`]).length;
    return `${uploaded} de ${keys.length} cargados`;
});

const documentsComplete = computed(() => Object.keys(DOCUMENT_LABELS).every((key) => profile.value?.[`has_${key}`]));

function onDocumentChange(key, event) {
    documentFiles.value[key] = event.target.files?.[0] || null;
}

function toggleCoverageSector(sectorId) {
    const index = coverageSectorIds.value.indexOf(sectorId);
    if (index === -1) coverageSectorIds.value.push(sectorId);
    else coverageSectorIds.value.splice(index, 1);
}

async function saveCoverageSectors() {
    coverageSaving.value = true;
    coverageError.value = null;
    try {
        const updated = await updateCoverageSectors(coverageSectorIds.value);
        coverageSectorIds.value = updated.coverage_sector_ids || [];
        openSheet.value = null;
        successFeedback();
        notify.success('Zona de trabajo actualizada.');
    } catch (e) {
        coverageError.value = e.message || 'No se pudo actualizar la zona de trabajo.';
    } finally {
        coverageSaving.value = false;
    }
}

function fillFromProfile(data) {
    profile.value = data;
    if (!data) return;

    vehicleMake.value = data.vehicle_make || '';
    vehicleModel.value = data.vehicle_model || '';
    vehicleColor.value = data.vehicle_color || '';
    vehicleType.value = data.vehicle_type || '';
    vehiclePlate.value = data.vehicle_plate || '';
    vehicleYear.value = data.vehicle_year || '';
    passengerCapacity.value = data.passenger_capacity || '';
    hasTrunk.value = !!data.has_trunk;
    amenities.value = data.vehicle_amenities || [];
    ratePerKm.value = data.rate_per_km ?? '';
    minimumFare.value = data.minimum_fare ?? '';
    maxRequestDistanceKm.value = data.max_request_distance_km ?? '';
    acceptsCash.value = !!data.accepts_cash;
    acceptsTransfer.value = !!data.accepts_transfer;
    hasInsurance.value = !!data.has_insurance;
    isPublic.value = !!data.is_public;
    profilePublic.value = !!data.profile_public;
}

onMounted(async () => {
    user.value = await getStoredUser();
    if (user.value?.role !== 'conductor') {
        router.replace({ name: 'home' });
        return;
    }

    try {
        const data = await fetchDriverProfile();
        vehicleTypes.value = data.vehicle_types;
        vehicleAmenities.value = data.vehicle_amenities;
        fillFromProfile(data.profile);
        coverageSectorIds.value = data.profile?.coverage_sector_ids || [];
    } catch (e) {
        error.value = e.message || 'No se pudo cargar el perfil de conductor.';
    } finally {
        loading.value = false;
    }

    try {
        cities.value = await fetchCities();
        // Arranca en la ciudad de algún sector ya marcado (si tiene), si no en
        // la primera del catálogo.
        const cityWithExistingSector = cities.value.find((city) =>
            city.sectors.some((sector) => coverageSectorIds.value.includes(sector.id)));
        coverageCityId.value = cityWithExistingSector?.id ?? cities.value[0]?.id ?? null;
    } catch {
        // El selector de zona es un extra: si el catálogo falla, el resto del
        // perfil sigue funcionando.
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

// Un solo guardado para todas las hojas: el endpoint recibe el perfil completo,
// así que manda siempre el estado actual de todos los campos y lo que cambió en
// la hoja abierta viaja junto con el resto sin tocarlo.
async function save(successMessage = 'Perfil actualizado.') {
    saving.value = true;
    error.value = null;
    try {
        const updated = await updateDriverProfile({
            vehicle_make: vehicleMake.value,
            vehicle_model: vehicleModel.value,
            vehicle_color: vehicleColor.value,
            vehicle_type: vehicleType.value,
            vehicle_plate: vehiclePlate.value,
            vehicle_year: vehicleYear.value,
            passenger_capacity: passengerCapacity.value,
            has_trunk: hasTrunk.value,
            vehicle_amenities: amenities.value,
            rate_per_km: ratePerKm.value,
            minimum_fare: minimumFare.value,
            max_request_distance_km: maxRequestDistanceKm.value,
            accepts_cash: acceptsCash.value,
            accepts_transfer: acceptsTransfer.value,
            has_insurance: hasInsurance.value,
            is_public: isPublic.value,
            profile_public: profilePublic.value,
            country_code: phoneLocal.value ? countryCode.value : null,
            phone_local: phoneLocal.value,
        }, documentFiles.value);

        fillFromProfile(updated);
        documentFiles.value = { identity_document: null, license_photo: null, police_record: null };
        phoneLocal.value = '';
        openSheet.value = null;
        successFeedback();
        notify.success(successMessage);
    } catch (e) {
        error.value = e.message || 'No se pudo actualizar el perfil de conductor.';
        notify.error(error.value);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <MobileShell
        v-if="user"
        :role="user.role"
        :user-name="user.name"
        title="Perfil de conductor"
        subtitle="Vehículo, tarifas y documentos"
        back
    >
        <main class="mobile-page driver">
            <div v-if="loading" class="loading">
                <span class="ui-skeleton" style="height: 4.5rem" />
                <span class="ui-skeleton" style="height: 14rem" />
            </div>

            <p v-else-if="error" class="mobile-alert">{{ error }}</p>

            <template v-else>
                <!-- Documentos incompletos es lo que frena la aprobación: va
                     arriba, como aviso, y no escondido al final del formulario. -->
                <section v-if="!documentsComplete" class="alert-card">
                    <span class="alert-card__icon"><AppIcon name="alert" :size="18" /></span>
                    <div class="alert-card__copy">
                        <strong>Te faltan documentos</strong>
                        <small>{{ documentsSummary }}. Hasta completarlos, tu verificación queda pendiente.</small>
                    </div>
                    <AppButton size="sm" @click="openSheet = 'documents'">Cargar</AppButton>
                </section>

                <!-- Índice del perfil -->
                <section class="rows">
                    <button type="button" class="row" @click="openSheet = 'vehicle'">
                        <span class="row__icon"><AppIcon name="car" :size="18" /></span>
                        <span class="row__copy">
                            <strong>Mi vehículo</strong>
                            <small class="ui-clamp-1">{{ vehicleSummary }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button type="button" class="row" @click="openSheet = 'fares'">
                        <span class="row__icon"><AppIcon name="cash" :size="18" /></span>
                        <span class="row__copy">
                            <strong>Mis tarifas</strong>
                            <small class="ui-clamp-1">{{ fareSummary }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button v-if="cities.length" type="button" class="row" @click="openSheet = 'coverage'">
                        <span class="row__icon"><AppIcon name="pin" :size="18" /></span>
                        <span class="row__copy">
                            <strong>Zona de trabajo</strong>
                            <small class="ui-clamp-1">{{ coverageSummary }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button type="button" class="row" @click="openSheet = 'payments'">
                        <span class="row__icon"><AppIcon name="wallet" :size="18" /></span>
                        <span class="row__copy">
                            <strong>Cobros y visibilidad</strong>
                            <small class="ui-clamp-1">{{ paymentsSummary }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button type="button" class="row" @click="openSheet = 'documents'">
                        <span class="row__icon" :class="{ ok: documentsComplete }">
                            <AppIcon :name="documentsComplete ? 'check-circle' : 'id-card'" :size="18" />
                        </span>
                        <span class="row__copy">
                            <strong>Documentos</strong>
                            <small class="ui-clamp-1">{{ documentsSummary }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>

                    <button type="button" class="row" @click="openSheet = 'phone'">
                        <span class="row__icon"><AppIcon name="phone" :size="18" /></span>
                        <span class="row__copy">
                            <strong>Teléfono</strong>
                            <small class="ui-clamp-1 ui-num">{{ user.phone || 'Sin número' }}</small>
                        </span>
                        <AppIcon name="chevron-right" :size="18" />
                    </button>
                </section>

                <RouterLink class="shortcut" :to="{ name: 'driver-stats' }">
                    <span class="shortcut__icon"><AppIcon name="award" :size="18" /></span>
                    <span class="shortcut__copy">
                        <strong>Mis indicadores</strong>
                        <small>Ganancias, medallas e historial</small>
                    </span>
                    <AppIcon name="chevron-right" :size="18" />
                </RouterLink>
            </template>
        </main>

        <!-- ============ Vehículo ============ -->
        <AppSheet :open="openSheet === 'vehicle'" eyebrow="Mi vehículo" title="Datos del vehículo" @close="openSheet = null">
            <form id="vehicle-form" class="form" @submit.prevent="save('Vehículo actualizado.')">
                <p class="ui-dim">
                    Una vez completos y verificados, estos datos quedan fijos. Para corregirlos después, escribe a soporte.
                </p>

                <div class="two-cols">
                    <label class="mobile-field"><span>Marca</span><input v-model="vehicleMake" class="mobile-input" required></label>
                    <label class="mobile-field"><span>Modelo</span><input v-model="vehicleModel" class="mobile-input" required></label>
                </div>

                <div class="two-cols">
                    <label class="mobile-field"><span>Color</span><input v-model="vehicleColor" class="mobile-input" required></label>
                    <label class="mobile-field"><span>Año</span><input v-model="vehicleYear" class="mobile-input" type="number" required></label>
                </div>

                <label class="mobile-field">
                    <span>Tipo de vehículo</span>
                    <select v-model="vehicleType" class="mobile-input" required>
                        <option value="" disabled>Selecciona uno</option>
                        <option v-for="(label, key) in vehicleTypes" :key="key" :value="key">{{ label }}</option>
                    </select>
                </label>

                <label class="mobile-field">
                    <span>Placa</span>
                    <input v-model="vehiclePlate" class="mobile-input ui-num" required>
                </label>

                <label class="mobile-field">
                    <span>Capacidad de pasajeros</span>
                    <input v-model="passengerCapacity" class="mobile-input" type="number" min="1" max="8" required>
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Tiene cajuela</strong>
                        <small>Los clientes pueden pedir cajuela al solicitar</small>
                    </span>
                    <input v-model="hasTrunk" type="checkbox" class="switch">
                </label>

                <fieldset class="block">
                    <legend class="ui-label">Comodidades declaradas</legend>
                    <div class="checks">
                        <label v-for="(info, key) in vehicleAmenities" :key="key" class="check" :class="{ on: amenities.includes(key) }">
                            <input v-model="amenities" type="checkbox" :value="key">
                            <span>{{ info.label }}</span>
                        </label>
                    </div>
                </fieldset>
            </form>

            <template #footer>
                <AppButton type="submit" form="vehicle-form" size="lg" block :loading="saving">Guardar vehículo</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Tarifas ============ -->
        <AppSheet :open="openSheet === 'fares'" eyebrow="Mis tarifas" title="Cuánto cobras" @close="openSheet = null">
            <form id="fares-form" class="form" @submit.prevent="save('Tarifas actualizadas.')">
                <p class="ui-dim">
                    Tú defines tu tarifa: la plataforma no te impone un precio. Sobre esta tarifa se calcula lo que ve
                    el cliente al pedirte una carrera.
                </p>

                <label class="mobile-field">
                    <span>Tarifa por kilómetro</span>
                    <input v-model="ratePerKm" class="mobile-input ui-num" type="number" step="0.01" min="0" required>
                </label>

                <label class="mobile-field">
                    <span>Tarifa mínima (opcional)</span>
                    <input v-model="minimumFare" class="mobile-input ui-num" type="number" step="0.01" min="0">
                    <small class="field-hint">Para carreras cortas. No puede superar la mínima de la plataforma.</small>
                </label>

                <label class="mobile-field">
                    <span>Distancia máxima de solicitudes (km, opcional)</span>
                    <input v-model="maxRequestDistanceKm" class="mobile-input ui-num" type="number" min="1" max="500">
                    <small class="field-hint">No recibirás solicitudes de clientes más lejos que esto.</small>
                </label>
            </form>

            <template #footer>
                <AppButton type="submit" form="fares-form" size="lg" block :loading="saving">Guardar tarifas</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Zona de trabajo ============ -->
        <AppSheet :open="openSheet === 'coverage'" eyebrow="Zona de trabajo" title="¿Dónde aceptas carreras?" @close="openSheet = null">
            <p class="ui-dim">
                Elige tu ciudad y marca los sectores donde sí trabajas. Los clientes podrán encontrarte filtrando por
                sector en el directorio.
            </p>

            <label class="mobile-field coverage-city">
                <span>Ciudad</span>
                <select v-model="coverageCityId" class="mobile-input">
                    <option v-for="city in cities" :key="city.id" :value="city.id">{{ city.name }}</option>
                </select>
            </label>

            <div class="sectors">
                <label
                    v-for="sector in coverageCitySectors"
                    :key="sector.id"
                    class="sector"
                    :class="{ on: coverageSectorIds.includes(sector.id) }"
                >
                    <input
                        type="checkbox"
                        :checked="coverageSectorIds.includes(sector.id)"
                        @change="toggleCoverageSector(sector.id)"
                    >
                    <AppIcon v-if="coverageSectorIds.includes(sector.id)" name="check" :size="13" :stroke="2.6" />
                    <span>{{ sector.name }}</span>
                </label>
                <p v-if="!coverageCitySectors.length" class="ui-dim">Todavía no hay sectores cargados para esta ciudad.</p>
            </div>

            <p v-if="coverageSectorIds.length" class="ui-dim total">
                {{ coverageSummary }} en total (contando todas las ciudades).
            </p>
            <p v-if="coverageError" class="mobile-alert">{{ coverageError }}</p>

            <template #footer>
                <AppButton size="lg" block :loading="coverageSaving" @click="saveCoverageSectors">
                    Guardar zona de trabajo
                </AppButton>
            </template>
        </AppSheet>

        <!-- ============ Cobros y visibilidad ============ -->
        <AppSheet :open="openSheet === 'payments'" eyebrow="Cobros" title="Cómo cobras y te ven" @close="openSheet = null">
            <div class="form">
                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Acepto efectivo</strong>
                        <small>El cliente te paga al terminar el viaje</small>
                    </span>
                    <input v-model="acceptsCash" type="checkbox" class="switch">
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Acepto transferencia</strong>
                        <small>Se muestran tus cuentas durante el viaje</small>
                    </span>
                    <input v-model="acceptsTransfer" type="checkbox" class="switch">
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Cuento con seguro</strong>
                        <small>Representante, pasajeros y vehículo</small>
                    </span>
                    <input v-model="hasInsurance" type="checkbox" class="switch">
                </label>

                <hr class="ui-divider">

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Aparecer en el directorio público</strong>
                        <small>Clientes que no te conocen pueden encontrarte (según tu plan)</small>
                    </span>
                    <input v-model="isPublic" type="checkbox" class="switch">
                </label>

                <label class="toggle">
                    <span class="toggle__copy">
                        <strong>Perfil público con enlace</strong>
                        <small>Cualquiera con el enlace puede ver tu perfil y reputación</small>
                    </span>
                    <input v-model="profilePublic" type="checkbox" class="switch">
                </label>
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" @click="save('Preferencias actualizadas.')">Guardar</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Documentos ============ -->
        <AppSheet :open="openSheet === 'documents'" eyebrow="Verificación" title="Documentos" @close="openSheet = null">
            <p class="ui-dim">
                Los revisa un administrador. Puedes subir fotos o PDF; mientras falte alguno, tu verificación queda
                pendiente.
            </p>

            <div class="documents">
                <div v-for="(label, key) in DOCUMENT_LABELS" :key="key" class="document">
                    <span class="document__state" :class="{ ok: profile?.[`has_${key}`] }">
                        <AppIcon :name="profile?.[`has_${key}`] ? 'check-circle' : 'upload'" :size="17" />
                    </span>
                    <span class="document__copy">
                        <strong>{{ label }}</strong>
                        <small>
                            {{ documentFiles[key]
                                ? `Listo para subir: ${documentFiles[key].name}`
                                : profile?.[`has_${key}`] ? 'Ya cargado' : 'Sin cargar' }}
                        </small>
                    </span>
                    <label class="document__pick">
                        {{ profile?.[`has_${key}`] ? 'Cambiar' : 'Elegir' }}
                        <input type="file" accept="image/*,.pdf" @change="onDocumentChange(key, $event)">
                    </label>
                </div>
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" @click="save('Documentos enviados.')">Subir documentos</AppButton>
            </template>
        </AppSheet>

        <!-- ============ Teléfono ============ -->
        <AppSheet :open="openSheet === 'phone'" eyebrow="Contacto" title="Cambiar teléfono" @close="openSheet = null">
            <p class="ui-dim">
                Déjalo en blanco si no quieres cambiarlo. Un número nuevo pide verificación por WhatsApp.
            </p>

            <div class="phone-row">
                <select v-model="countryCode" class="mobile-input phone-row__code" aria-label="Código de país">
                    <option v-for="code in countryCodes" :key="code" :value="code">{{ code }}</option>
                </select>
                <input
                    v-model="phoneLocal"
                    class="mobile-input ui-num"
                    inputmode="numeric"
                    placeholder="Nuevo número"
                    maxlength="15"
                    @input="phoneLocal = filterPhoneInput($event)"
                >
            </div>

            <template #footer>
                <AppButton size="lg" block :loading="saving" :disabled="!phoneLocal" @click="save('Número actualizado.')">
                    Guardar número
                </AppButton>
            </template>
        </AppSheet>
    </MobileShell>

    <main v-else class="mobile-page loading">
        <span class="ui-skeleton" style="height: 4.5rem" />
        <span class="ui-skeleton" style="height: 14rem" />
    </main>
</template>

<style scoped>
.driver { display: grid; gap: var(--sp-4); align-content: start; }
.loading { display: grid; gap: var(--sp-3); }

.alert-card {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid color-mix(in srgb, var(--arka-warning) 35%, transparent);
    border-radius: var(--r-xl);
    background: var(--arka-warning-soft);
}
.alert-card__icon {
    width: 2.4rem;
    height: 2.4rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-md);
    background: var(--arka-card);
    color: var(--arka-warning);
}
.alert-card__copy { min-width: 0; display: grid; gap: .1rem; }
.alert-card__copy strong { font-size: var(--fs-sm); }
.alert-card__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.4; }

.rows {
    display: grid;
    gap: .1rem;
    padding: .25rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card);
    box-shadow: var(--sh-1);
}

.row {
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
.row:active { background: var(--arka-primary-soft); }
.row__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.row__icon.ok { background: var(--arka-primary-soft); color: var(--arka-primary); }
.row__copy { min-width: 0; display: grid; gap: .1rem; }
.row__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.row__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

.shortcut {
    padding: var(--sp-3);
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border: 1px solid var(--arka-border);
    border-radius: var(--r-xl);
    background: var(--arka-card-strong);
    color: var(--arka-text);
    text-decoration: none;
}
.shortcut__icon {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
}
.shortcut__copy { min-width: 0; display: grid; gap: .1rem; }
.shortcut__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.shortcut__copy small { color: var(--arka-muted); font-size: var(--fs-xs); }

/* --- Formularios de las hojas --- */
.form { display: grid; gap: var(--sp-3); padding-top: .2rem; }
.two-cols { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sp-2); }
.field-hint { color: var(--arka-faint); font-size: var(--fs-xs); line-height: 1.4; }

.block { margin: 0; padding: var(--sp-3) 0 0; border: 0; border-top: 1px solid var(--arka-border); display: grid; gap: var(--sp-2); }
.block legend { padding: 0; }

/* Comodidades como píldoras que se marcan: una lista de checkboxes cuadrados
   obliga a leer cada línea para ver qué está activo. */
.checks { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.check {
    min-height: 2.4rem;
    padding: 0 .7rem;
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-card);
    color: var(--arka-muted);
    font-size: var(--fs-xs);
    font-weight: 650;
}
.check input { display: none; }
.check.on { border-color: var(--arka-primary); background: var(--arka-primary-soft); color: var(--arka-primary); }

.toggle {
    min-height: 3.5rem;
    padding: var(--sp-2) 0;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
}
.toggle__copy { min-width: 0; display: grid; gap: .1rem; }
.toggle__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.toggle__copy small { color: var(--arka-muted); font-size: var(--fs-xs); line-height: 1.4; }

.switch {
    appearance: none;
    position: relative;
    width: 3rem;
    height: 1.7rem;
    flex: 0 0 auto;
    margin: 0;
    border-radius: var(--r-full);
    background: var(--arka-track);
    transition: background var(--t-base) var(--ease-out);
}
.switch::after {
    content: '';
    position: absolute;
    top: .2rem;
    left: .2rem;
    width: 1.3rem;
    height: 1.3rem;
    border-radius: 50%;
    background: #fff;
    box-shadow: var(--sh-1);
    transition: transform var(--t-base) var(--ease-spring);
}
.switch:checked { background: var(--arka-primary); }
.switch:checked::after { transform: translateX(1.3rem); }

.coverage-city { margin: var(--sp-3) 0; }
.sectors { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.sector {
    min-height: 2.4rem;
    padding: 0 .7rem;
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    border: 1px solid var(--arka-border);
    border-radius: var(--r-full);
    background: var(--arka-card);
    color: var(--arka-muted);
    font-size: var(--fs-xs);
    font-weight: 650;
}
.sector input { display: none; }
.sector.on { border-color: var(--arka-primary); background: var(--arka-primary-soft); color: var(--arka-primary); }
.total { margin-top: var(--sp-3); }

.documents { margin-top: var(--sp-3); display: grid; gap: .1rem; }
.document {
    padding: var(--sp-2) 0;
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: var(--sp-3);
    border-bottom: 1px solid var(--arka-border);
}
.document:last-child { border-bottom: 0; }
.document__state {
    width: 2.25rem;
    height: 2.25rem;
    display: grid;
    place-items: center;
    border-radius: var(--r-sm);
    background: var(--arka-surface);
    color: var(--arka-muted);
}
.document__state.ok { background: var(--arka-primary-soft); color: var(--arka-primary); }
.document__copy { min-width: 0; display: grid; gap: .1rem; }
.document__copy strong { font-size: var(--fs-sm); font-weight: 700; }
.document__copy small { color: var(--arka-muted); font-size: var(--fs-xs); word-break: break-word; }
.document__pick {
    padding: .45rem .7rem;
    border: 1px solid var(--arka-primary-ring);
    border-radius: var(--r-md);
    background: var(--arka-primary-soft);
    color: var(--arka-primary);
    font-size: var(--fs-xs);
    font-weight: 750;
    white-space: nowrap;
}
.document__pick input { display: none; }

.phone-row { margin-top: var(--sp-3); display: grid; grid-template-columns: 6rem minmax(0, 1fr); gap: var(--sp-2); }
.phone-row__code { padding-inline: .6rem; font-variant-numeric: tabular-nums; }
</style>
