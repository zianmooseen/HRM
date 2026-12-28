<template>
  <main class="invitation-page">
    <section class="invitation-panel">
      <h1>{{ $t("Create your HRM login") }}</h1>
      <InterfaceLanguageSelect />
      <template v-if="complete">
        <p role="status">{{ $t("Your account is ready.") }}</p>
        <NuxtLink to="/login">{{ $t("Sign in") }}</NuxtLink>
      </template>
      <form v-else-if="token" class="form-grid" @submit.prevent="submit">
        <label>
          {{ $t("Username") }}
          <input v-model.trim="username" autocomplete="username" pattern="[A-Za-z0-9._\-]+" maxlength="255" required>
        </label>
        <label>
          {{ $t("Password") }}
          <input v-model="password" type="password" autocomplete="new-password" minlength="12" required>
        </label>
        <label>
          {{ $t("Confirm password") }}
          <input v-model="confirmation" type="password" autocomplete="new-password" required>
        </label>
        <p v-if="error" class="error" role="alert">{{ $t(error) }}</p>
        <button type="submit" :disabled="saving">{{ saving ? $t("Creating account...") : $t("Create account") }}</button>
      </form>
      <p v-else-if="ready">{{ $t("Open the invitation link from your email or ask your HR administrator for a new one.") }}</p>
    </section>
  </main>
</template>

<script setup lang="ts">
definePageMeta({ layout: false })
useHead({ meta: [{ name: 'referrer', content: 'no-referrer' }] })

const api = useApiClient()
const ready = ref(false)
const complete = ref(false)
const saving = ref(false)
const username = ref('')
const password = ref('')
const confirmation = ref('')
const token = ref('')
const clientCode = ref('')
const error = ref('')

onMounted(() => {
  const params = new URLSearchParams(window.location.hash.slice(1))
  const client = params.get('client')
  const invite = params.get('token')
  if (invite && client && /^[A-Za-z0-9]{64}$/.test(invite)) {
    token.value = invite
    clientCode.value = client
  }
  window.history.replaceState(window.history.state, '', window.location.pathname)
  ready.value = true
})

async function submit() {
  saving.value = true
  error.value = ''
  try {
    const csrf = await api.csrf()
    if (!csrf.ok) throw new Error('Could not initialize a secure session.')
    await api.post('/employee-invitations/accept', {
      client_code: clientCode.value,
      token: token.value,
      username: username.value,
      password: password.value,
      password_confirmation: confirmation.value,
    })
    complete.value = true
    token.value = ''
    password.value = ''
    confirmation.value = ''
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to accept the invitation.')
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.invitation-page { min-height: 100vh; display: grid; place-items: center; background: var(--color-surface-muted); padding: 24px; }
.invitation-panel { width: min(100%, 420px); padding: 28px; background: white; border: 1px solid var(--color-border); border-radius: 12px; }
</style>
