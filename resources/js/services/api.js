import axios from 'axios';
import { clearAuth } from './auth';
import { networkState, toast } from './ux';

const api = axios.create({ baseURL: '/api', headers: { Accept: 'application/json' } });

api.interceptors.request.use((config) => {
    networkState.pendingCount += 1;
    const token = localStorage.getItem('token');
    if (token) config.headers.Authorization = `Bearer ${token}`;
    const company = localStorage.getItem('company_id');
    if (company) config.headers['X-Company-ID'] = company;
    return config;
});

api.interceptors.response.use(
    (response) => {
        networkState.pendingCount = Math.max(0, networkState.pendingCount - 1);
        const method = String(response.config?.method || 'get').toLowerCase();
        const url = String(response.config?.url || '');
        const msg = response.data?.message;
        if (
            ['post', 'put', 'patch', 'delete'].includes(method) &&
            msg &&
            msg !== 'OK' &&
            !url.includes('/login') &&
            !url.includes('/logout') &&
            !response.config?.silentToast
        ) {
            toast.success(msg);
        }
        return response;
    },
    (error) => {
        networkState.pendingCount = Math.max(0, networkState.pendingCount - 1);
        if (error.response?.status === 401) {
            clearAuth();
            if (location.pathname !== '/login') location.href = '/login';
        }
        return Promise.reject(error);
    }
);

export default api;
