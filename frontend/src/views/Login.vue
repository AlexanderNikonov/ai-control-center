<template>
  <div class="login-container">
    <div class="login-card">
      <div class="login-brand">
        <div class="login-brand-mark" aria-hidden="true"><Sparkles :size="21" /></div>
        <div>
          <h1>AlexanderPHP</h1>
          <p>AI Control Center</p>
        </div>
      </div>
      <p class="login-intro">Войдите, чтобы просмотреть состояние локальной ИИ-платформы.</p>
      
      <div v-if="error" class="error-message">
        {{ error }}
      </div>
      
      <form @submit.prevent="handleLogin">
        <div class="form-group">
          <label for="login-email">Электронная почта</label>
          <input
            id="login-email"
            v-model="form.email"
            type="email"
            required
            autocomplete="username"
          />
        </div>
        
        <div class="form-group">
          <label for="login-password">Пароль</label>
          <input
            id="login-password"
            v-model="form.password"
            type="password"
            required
            autocomplete="current-password"
          />
        </div>
        
        <button type="submit" :disabled="loading" class="login-btn">
          <span v-if="loading">Вход...</span>
          <span v-else>Войти</span>
        </button>
      </form>
      
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { Sparkles } from 'lucide-vue-next';
import api from '@/api/api';

const router = useRouter();
const loading = ref(false);
const error = ref('');
const form = ref({
  email: '',
  password: '',
});

const handleLogin = async () => {
  loading.value = true;
  error.value = '';
  
  try {
    const response = await api.auth.login(form.value);
    localStorage.setItem('auth_token', response.data.token);
    await router.push({ name: 'dashboard' });
  } catch (err: any) {
    error.value = err.response?.data?.message || 'Ошибка входа. Проверьте учетные данные.';
  } finally {
    loading.value = false;
  }
};
</script>
