import { API_BASE_URL } from '../apiBase';
import { getToken } from './auth';

async function headers(json = false) {
    const token = await getToken();
    return {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
        ...(json ? { 'Content-Type': 'application/json' } : {}),
    };
}

async function request(path, options = {}) {
    let response;
    try {
        response = await fetch(`${API_BASE_URL}/api/v1/courier/deliveries${path}`, options);
    } catch {
        throw new Error('No se pudo conectar con el servidor. Revisa tu conexión e inténtalo de nuevo.');
    }

    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const firstError = data.errors && Object.values(data.errors)[0]?.[0];
        throw new Error(firstError || data.message || 'No se pudo actualizar la entrega.');
    }
    return data;
}

export async function fetchCourierDeliveries() {
    return request('', { headers: await headers() });
}

export async function fetchCourierDelivery(id) {
    return request(`/${id}`, { headers: await headers() });
}

export async function claimCourierDelivery(id) {
    return request(`/${id}/claim`, { method: 'POST', headers: await headers(true), body: '{}' });
}

export async function rejectCourierDelivery(id) {
    return request(`/${id}/reject-offer`, { method: 'POST', headers: await headers(true), body: '{}' });
}

export async function advanceCourierDelivery(id, status, fields = {}) {
    const form = new FormData();
    if (fields.proofPhoto) form.append('proof_photo', fields.proofPhoto);
    if (fields.paymentMethod) form.append('payment_method', fields.paymentMethod);
    return request(`/${id}/advance/${status}`, { method: 'POST', headers: await headers(), body: form });
}

export async function reportCourierIncident(id, type, description) {
    return request(`/${id}/incidents`, {
        method: 'POST',
        headers: await headers(true),
        body: JSON.stringify({ type, description }),
    });
}
