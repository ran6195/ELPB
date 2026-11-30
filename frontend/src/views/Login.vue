<template>
  <!-- Login comune agli strumenti Edysma: logo, nome dello strumento, scheda centrata -->
  <div class="min-h-screen bg-gray-100 flex flex-col px-4">
    <main class="flex-1 flex items-center justify-center py-12">
      <div class="w-full max-w-lg bg-white border border-gray-200 rounded-lg shadow-sm px-6 py-10 sm:px-12">
        <div class="text-center">
          <img :src="logoUrl" alt="Edysma" class="mx-auto h-11 w-auto" width="101" height="44" />
          <p class="mt-1 text-[11px] font-bold tracking-[0.12em] text-gray-500">LANDING PAGE BUILDER</p>
          <h1 class="mt-4 text-2xl font-bold text-gray-900">Accedi</h1>
        </div>

        <form class="mt-8 space-y-5" @submit.prevent="handleLogin" novalidate>
          <div v-if="authStore.error" class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            {{ authStore.error }}
          </div>

          <div>
            <label for="email" class="block text-sm font-medium text-gray-900 mb-1.5">
              Email<sup class="text-red-600 ml-0.5" aria-hidden="true">*</sup>
            </label>
            <input
              id="email"
              v-model="email"
              name="email"
              type="email"
              autocomplete="email"
              required
              class="block w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm text-gray-900 shadow-sm focus:outline-none focus:ring-2"
            />
          </div>

          <div>
            <label for="password" class="block text-sm font-medium text-gray-900 mb-1.5">
              Password<sup class="text-red-600 ml-0.5" aria-hidden="true">*</sup>
            </label>
            <div class="flex rounded-lg shadow-sm">
              <input
                id="password"
                v-model="password"
                name="password"
                :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password"
                required
                class="relative focus:z-10 block w-full min-w-0 px-3 py-2.5 border border-gray-300 rounded-l-lg text-sm text-gray-900 focus:outline-none focus:ring-2"
              />
              <button
                type="button"
                class="shrink-0 px-3 -ml-px border border-gray-400 rounded-r-lg bg-white text-gray-600 hover:text-gray-900 hover:bg-gray-50"
                :aria-label="showPassword ? 'Nascondi la password' : 'Mostra la password'"
                :title="showPassword ? 'Nascondi la password' : 'Mostra la password'"
                :aria-pressed="showPassword"
                @click="showPassword = !showPassword"
              >
                <svg v-if="!showPassword" class="w-5 h-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                  <path d="M10 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z" />
                  <path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 010-1.186A10.004 10.004 0 0110 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0110 17c-4.257 0-7.893-2.66-9.336-6.41zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd" />
                </svg>
                <svg v-else class="w-5 h-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                  <path fill-rule="evenodd" d="M3.28 2.22a.75.75 0 00-1.06 1.06l14.5 14.5a.75.75 0 101.06-1.06l-1.745-1.745a10.029 10.029 0 003.3-4.38 1.651 1.651 0 000-1.185A10.004 10.004 0 009.999 3a9.956 9.956 0 00-4.744 1.194L3.28 2.22zM7.752 6.69l1.092 1.092a2.5 2.5 0 013.374 3.373l1.091 1.092a4 4 0 00-5.557-5.557z" clip-rule="evenodd" />
                  <path d="M10.748 13.93l2.523 2.523a9.987 9.987 0 01-3.27.547c-4.258 0-7.894-2.66-9.337-6.41a1.651 1.651 0 010-1.186A10.007 10.007 0 012.839 6.02L6.07 9.252a4 4 0 004.678 4.678z" />
                </svg>
              </button>
            </div>
          </div>

          <label class="flex items-center gap-3 text-sm text-gray-900 cursor-pointer select-none w-fit">
            <input v-model="remember" type="checkbox" class="w-4 h-4 rounded border-gray-400 text-blue-600 focus:ring-blue-500" />
            Ricordami
          </label>

          <button
            type="submit"
            :disabled="authStore.loading"
            class="w-full flex justify-center py-2.5 px-4 rounded-lg text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500 disabled:opacity-60 disabled:cursor-not-allowed"
          >
            {{ authStore.loading ? 'Accesso in corso…' : 'Accedi' }}
          </button>
        </form>
      </div>
    </main>

    <!-- Footer comune agli strumenti Edysma -->
    <footer class="py-6 text-center">
      <img :src="logoUrl" alt="Edysma" class="mx-auto h-10 w-auto" width="92" height="40" />
      <p class="mt-1 text-sm text-gray-600">
        Tutti i diritti riservati · Sistema realizzato da
        <a href="https://www.edysma.com" target="_blank" rel="noopener" class="text-blue-600 hover:text-blue-700 hover:underline">Edysma</a>
      </p>
    </footer>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '../stores/authStore'
import logoUrl from '../assets/edysma-logo.svg'

const router = useRouter()
const authStore = useAuthStore()

// Ultima scelta di "Ricordami" su questo browser
const REMEMBER_KEY = 'loginRemember'

const email = ref('')
const password = ref('')
const showPassword = ref(false)
const remember = ref(readRemember())

function readRemember() {
  try {
    return localStorage.getItem(REMEMBER_KEY) === '1'
  } catch (e) {
    return false
  }
}

watch(remember, (value) => {
  try {
    localStorage.setItem(REMEMBER_KEY, value ? '1' : '0')
  } catch (e) {
    // Preferenza non salvata: vale per questa visita
  }
})

const handleLogin = async () => {
  if (!email.value || !password.value) {
    authStore.error = 'Inserisci email e password'
    return
  }
  const success = await authStore.login(email.value, password.value, remember.value)

  if (success) {
    router.push('/')
  }
}
</script>
