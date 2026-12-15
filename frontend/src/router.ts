import { createRouter, createWebHistory } from 'vue-router';

const router = createRouter({
  history: createWebHistory((import.meta as any).env.BASE_URL || '/'),
  routes: [
    { path: '/login', name: 'login', component: () => import('../src/views/Login.vue'), meta: { requiresGuest: true } },
    { path: '/', redirect: '/dashboard' },
    { path: '/dashboard', name: 'dashboard', component: () => import('../src/views/DashboardView.vue'), meta: { requiresAuth: true, title: 'Обзор' } },
    { path: '/system', name: 'system', component: () => import('../src/views/SystemView.vue'), meta: { requiresAuth: true, title: 'Система' } },
    { path: '/gpu', name: 'gpu', component: () => import('../src/views/GPUView.vue'), meta: { requiresAuth: true, title: 'GPU' } },
    { path: '/gpu/:uuid', name: 'gpu-detail', component: () => import('../src/views/GpuDetailView.vue'), meta: { requiresAuth: true, title: 'GPU · история' } },
    { path: '/models', name: 'models', component: () => import('../src/views/ModelsView.vue'), meta: { requiresAuth: true, title: 'Модели' } },
    { path: '/llm-analytics', name: 'llm-analytics', component: () => import('../src/views/LlmAnalyticsView.vue'), meta: { requiresAuth: true, title: 'Аналитика LLM' } },
    { path: '/models/compare', name: 'model-compare', component: () => import('../src/views/ModelCompareView.vue'), meta: { requiresAuth: true, title: 'Сравнение моделей' } },
    { path: '/requests', name: 'requests', component: () => import('../src/views/RequestsView.vue'), meta: { requiresAuth: true, title: 'Запросы к LLM' } },
    { path: '/models/:modelId', name: 'model-detail', component: () => import('../src/views/ModelDetailView.vue'), meta: { requiresAuth: true, title: 'Модель · аналитика' } },
    { path: '/energy', name: 'energy', component: () => import('../src/views/EnergyView.vue'), meta: { requiresAuth: true, title: 'Энергопотребление' } },
    { path: '/storage', name: 'storage', component: () => import('../src/views/StorageView.vue'), meta: { requiresAuth: true, title: 'Хранилище' } },
    { path: '/database', name: 'database', component: () => import('../src/views/DatabaseStorageView.vue'), meta: { requiresAuth: true, title: 'База и хранение' } },
    { path: '/containers', name: 'containers', component: () => import('../src/views/ContainersView.vue'), meta: { requiresAuth: true, title: 'Контейнеры' } },
    { path: '/services', name: 'services', component: () => import('../src/views/ServicesView.vue'), meta: { requiresAuth: true, title: 'Сервисы' } },
    { path: '/logs', name: 'logs', component: () => import('../src/views/LogsView.vue'), meta: { requiresAuth: true, title: 'Журналы и события' } },
    { path: '/alerts', name: 'alerts', component: () => import('../src/views/AlertsView.vue'), meta: { requiresAuth: true, title: 'Оповещения' } },
    { path: '/settings', name: 'settings', component: () => import('../src/views/SettingsView.vue'), meta: { requiresAuth: true, title: 'Настройки' } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
});

router.beforeEach((to) => {
  const isAuthenticated = !!localStorage.getItem('auth_token');

  if (to.meta.requiresAuth && !isAuthenticated) {
    return { name: 'login' };
  } else if (to.meta.requiresGuest && isAuthenticated) {
    return { name: 'dashboard' };
  }
});

export default router;
