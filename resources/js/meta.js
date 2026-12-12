import { reactive } from 'vue';
import api from './api';

// Uygulama genelinde paylaşılan meta bilgisi (fontlar, sesler, API durumu)
export const meta = reactive({ loaded: false, fonts: [], voices: [], default_style: null, status: {} });

export async function loadMeta() {
    if (meta.loaded) return meta;
    const { data } = await api.get('/meta');
    Object.assign(meta, data, { loaded: true });
    return meta;
}

export const STAGES = {
    pending: 'Sırada',
    scripting: 'Senaryo yazılıyor',
    imaging: 'Görseller üretiliyor',
    animating: 'Sahneler canlandırılıyor',
    voicing: 'Seslendiriliyor',
    rendering: 'Video oluşturuluyor',
    done: 'Hazır',
    failed: 'Hata',
};
