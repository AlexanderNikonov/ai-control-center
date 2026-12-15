import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'

import './styles.css'

/**
 *AlexanderPHP AI Control Center
 *Основной файл приложения
 */

const app = createApp(App)

app.use(createPinia())
app.use(router)

app.mount('#app')
