import { env } from 'node:process'
import type { NuxtConfig } from 'nuxt/schema'

export default {
  srcDir: 'app',
  buildDir: env.HRM_QA_BUILD_DIR || '.nuxt',
  modules: ['@pinia/nuxt', '@nuxt/eslint'],
  css: ['driver.js/dist/driver.css', '~/assets/css/main.css'],
  runtimeConfig: {
    public: {
      apiBaseUrl: env.NUXT_PUBLIC_API_BASE_URL || 'http://localhost:8000/api',
    },
  },
  typescript: {
    strict: true,
  },
} satisfies NuxtConfig
