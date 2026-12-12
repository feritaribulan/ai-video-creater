import axios from 'axios';

const api = axios.create({ baseURL: '/api', headers: { Accept: 'application/json' } });

export function errorMessage(e) {
    const d = e?.response?.data;
    if (d?.errors) return Object.values(d.errors).flat().join(' ');
    return d?.message || e?.message || 'Bir hata oluştu';
}

export const storageUrl = (path) => (path ? `/storage/${path}` : null);

export default api;
