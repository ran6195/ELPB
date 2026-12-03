import { onMounted, onUnmounted } from 'vue'
import apiClient from '../api/axios'

/**
 * Segnale di presenza per "La giornata" del pannello admin: ogni 2 minuti, solo con
 * un utente collegato e la finestra visibile, GET /api/auth/ping aggiorna l'ultima
 * attività della sessione (il server la riscrive al massimo una volta al minuto).
 * Al ritorno sulla finestra parte subito se l'ultimo segnale è più vecchio di 2 minuti.
 *
 * fetch e non apiClient: con un token scaduto l'interceptor del 401 ricaricherebbe
 * la pagina; ci penserà la prossima azione dell'utente. Non parte sulle landing
 * (anteprima e pagine pubbliche: shouldPing restituisce false).
 */
const INTERVAL = 2 * 60 * 1000

export function usePresence(shouldPing) {
  let timer = null
  let lastPing = 0

  function ping() {
    const token = localStorage.getItem('token')
    if (!token || document.hidden || !shouldPing()) return
    lastPing = Date.now()
    fetch(`${apiClient.defaults.baseURL}/auth/ping`, {
      headers: { Authorization: `Bearer ${token}` },
      cache: 'no-store'
    }).catch(() => {})
  }

  function onVisible() {
    if (!document.hidden && Date.now() - lastPing >= INTERVAL) ping()
  }

  onMounted(() => {
    timer = setInterval(ping, INTERVAL)
    document.addEventListener('visibilitychange', onVisible)
  })

  onUnmounted(() => {
    clearInterval(timer)
    document.removeEventListener('visibilitychange', onVisible)
  })
}
