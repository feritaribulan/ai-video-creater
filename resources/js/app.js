import { createApp } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import App from './App.vue';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'contents', component: () => import('./pages/Contents.vue') },
        { path: '/new', name: 'create', component: () => import('./pages/ContentCreate.vue') },
        { path: '/contents/:id', name: 'content', component: () => import('./pages/ContentDetail.vue'), props: true },
        { path: '/templates', name: 'templates', component: () => import('./pages/Templates.vue') },
        { path: '/templates/new', name: 'template-new', component: () => import('./pages/TemplateEdit.vue') },
        { path: '/templates/:id', name: 'template', component: () => import('./pages/TemplateEdit.vue'), props: true },
        { path: '/music', name: 'music', component: () => import('./pages/Music.vue') },
    ],
});

createApp(App).use(router).mount('#app');
