<template>
  <div class="bg-white rounded-lg shadow">
    <div class="px-6 py-4 border-b border-gray-200 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-lg font-medium text-gray-900">La giornata</h2>
        <p class="text-sm text-gray-500 mt-1">
          Cosa è successo da mezzanotte<template v-if="data"> alle {{ clock(data.now) }}</template>: accessi, sessioni,
          operazioni e lead. I numeri si calcolano a ogni apertura e con «Aggiorna».
        </p>
      </div>
      <button
        type="button"
        class="px-4 py-1.5 rounded-lg text-sm font-medium border border-gray-300 text-gray-700 hover:bg-gray-50 disabled:opacity-50 whitespace-nowrap"
        :disabled="loading"
        @click="load"
      >
        {{ loading ? 'Aggiornamento…' : 'Aggiorna' }}
      </button>
    </div>

    <div class="p-6 space-y-8">
      <div v-if="error" class="rounded-md bg-red-50 p-3 text-sm text-red-800">{{ error }}</div>
      <div v-if="!data && loading" class="text-center py-8 text-gray-500">Caricamento...</div>

      <template v-if="data">
        <div v-if="!data.sessions_available" class="rounded-md bg-amber-50 p-3 text-sm text-amber-800">
          La tabella delle sessioni non c'è ancora nel database (sessioni_utenti.sql): sessioni e tempi non sono
          disponibili, persone e operazioni vengono dal registro attività.
        </div>

        <!-- Numeri in testa -->
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
          <div class="rounded-xl border border-gray-200 p-4">
            <p class="text-sm text-gray-500">Persone entrate oggi</p>
            <p class="text-3xl font-semibold text-gray-900 tabular-nums">{{ s.people }}</p>
            <p class="text-sm text-gray-500">
              {{ plural(s.sessions, 'sessione', 'sessioni') }} · {{ plural(s.logins, 'accesso', 'accessi') }} con password<template v-if="s.logins_failed"> · <span class="text-red-700">{{ plural(s.logins_failed, 'accesso fallito', 'accessi falliti') }}</span></template>
            </p>
          </div>
          <div class="rounded-xl border border-gray-200 p-4">
            <p class="text-sm text-gray-500">Sessioni aperte adesso</p>
            <p class="text-3xl font-semibold text-gray-900 tabular-nums">{{ s.open_now }}</p>
            <p class="text-sm text-gray-500">di cui {{ s.active_now }} con l'app aperta</p>
          </div>
          <div class="rounded-xl border border-gray-200 p-4">
            <p class="text-sm text-gray-500">Operazioni oggi</p>
            <p class="text-3xl font-semibold text-gray-900 tabular-nums">{{ s.operations }}</p>
            <p class="text-sm text-gray-500">{{ plural(s.views, 'consultazione', 'consultazioni') }} a parte</p>
          </div>
          <div class="rounded-xl border border-gray-200 p-4">
            <p class="text-sm text-gray-500">Lead arrivati oggi</p>
            <p class="text-3xl font-semibold text-gray-900 tabular-nums">{{ s.leads }}</p>
            <p class="text-sm text-gray-500">{{ leadNote || 'nessuna prova, doppione o invio bloccato' }}</p>
          </div>
        </div>

        <!-- Sessioni aperte adesso -->
        <section v-if="data.sessions_available">
          <h3 class="text-base font-medium text-gray-900 mb-2">Sessioni aperte adesso</h3>
          <p v-if="!data.open_sessions.length" class="text-sm text-gray-500">Nessuna sessione aperta.</p>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
              <thead class="bg-gray-100">
                <tr>
                  <th :class="th">Persona</th>
                  <th :class="th">Ruolo</th>
                  <th :class="th">Dalle</th>
                  <th :class="th">Ultima attività</th>
                  <th :class="[th, 'text-right']">Durata</th>
                  <th :class="th">Stato</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in data.open_sessions" :key="row.id" class="hover:bg-gray-50">
                  <td :class="[td, 'font-medium text-gray-900']">{{ row.user_name || `Utente #${row.user_id}` }}</td>
                  <td :class="td">{{ row.role_label }}</td>
                  <td :class="td">{{ when(row.started_at) }}</td>
                  <td :class="td">{{ when(row.last_activity_at) }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ duration(row.duration_seconds) }}</td>
                  <td :class="td"><StatusBadge :status="row.status" /></td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Chi è entrato oggi -->
        <section>
          <h3 class="text-base font-medium text-gray-900 mb-2">Chi è entrato oggi</h3>
          <p v-if="!data.people.length" class="text-sm text-gray-500">Nessuno, per ora.</p>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
              <thead class="bg-gray-100">
                <tr>
                  <th :class="th">Persona</th>
                  <th :class="th">Prima entrata</th>
                  <th :class="th">Ultima attività</th>
                  <th :class="[th, 'text-right']">Sessioni</th>
                  <th :class="[th, 'text-right']">Tempo nell'app</th>
                  <th :class="[th, 'text-right']">Operazioni</th>
                  <th :class="[th, 'text-right']">Consultazioni</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in data.people" :key="row.user_id" class="hover:bg-gray-50">
                  <td :class="td">
                    <span class="flex items-center gap-1.5 font-medium text-gray-900">
                      <span v-if="row.open_now" class="w-1.5 h-1.5 rounded-full bg-green-500" title="App aperta adesso"></span>
                      {{ row.user_name || `Utente #${row.user_id}` }}
                    </span>
                    <span class="block text-xs text-gray-500">{{ row.role_label }}</span>
                  </td>
                  <td :class="td">{{ when(row.first_at) }}</td>
                  <td :class="td">{{ when(row.last_at) }}</td>
                  <td :class="[td, 'text-right tabular-nums']">
                    <span v-if="row.sessions">{{ row.sessions }}</span>
                    <span v-else class="text-xs text-gray-500" title="Voci nel registro attività ma nessuna sessione registrata: entrata prima del rilascio del tracciamento">non tracciata</span>
                  </td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.sessions ? duration(row.seconds) : '—' }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.operations }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.views }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Sessioni di oggi -->
        <section v-if="data.sessions_available">
          <h3 class="text-base font-medium text-gray-900 mb-2">Sessioni di oggi</h3>
          <p v-if="!data.sessions.length" class="text-sm text-gray-500">Nessuna sessione da mezzanotte.</p>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
              <thead class="bg-gray-100">
                <tr>
                  <th :class="th">Persona</th>
                  <th :class="th">Entrata</th>
                  <th :class="th">Uscita o ultima attività</th>
                  <th :class="[th, 'text-right']">Durata</th>
                  <th :class="th">Stato</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in data.sessions" :key="row.id" class="hover:bg-gray-50">
                  <td :class="td">
                    <span class="font-medium text-gray-900">{{ row.user_name || `Utente #${row.user_id}` }}</span>
                    <span class="block text-xs text-gray-500">{{ row.role_label }}</span>
                  </td>
                  <td :class="td">
                    {{ when(row.started_at) }}
                    <span class="block text-xs text-gray-500">
                      {{ [row.remember ? 'con «Ricordami»' : '', row.resumed ? 'già aperta prima del tracciamento' : ''].filter(Boolean).join(' · ') }}
                    </span>
                  </td>
                  <td :class="td">{{ when(row.ended_at || row.last_activity_at) }}</td>
                  <td :class="[td, 'text-right tabular-nums']">
                    {{ duration(row.duration_seconds) }}
                    <span v-if="row.started_yesterday" class="block text-xs text-gray-500">da mezzanotte</span>
                  </td>
                  <td :class="td"><StatusBadge :status="row.status" /></td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Operazioni per tipo -->
        <section>
          <h3 class="text-base font-medium text-gray-900 mb-2">Operazioni per tipo</h3>
          <p v-if="!data.operations.length" class="text-sm text-gray-500">Nessuna operazione da mezzanotte.</p>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
              <thead class="bg-gray-100">
                <tr>
                  <th :class="th">Operazione</th>
                  <th :class="[th, 'text-right']">Volte</th>
                  <th :class="[th, 'text-right']">Persone</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in data.operations" :key="row.action" class="hover:bg-gray-50">
                  <td :class="[td, 'text-gray-900']" :title="row.action">{{ row.label }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.count }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.people }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Lead di oggi -->
        <section>
          <h3 class="text-base font-medium text-gray-900 mb-2">Lead di oggi per azienda</h3>
          <p v-if="!data.leads.rows.length" class="text-sm text-gray-500">Nessun lead da mezzanotte.</p>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
              <thead class="bg-gray-100">
                <tr>
                  <th :class="th">Azienda</th>
                  <th :class="th">Pagina</th>
                  <th :class="[th, 'text-right']">Lead</th>
                  <th :class="th">Siti</th>
                  <th :class="[th, 'text-right']" title="Moduli inviati dall'anteprima dell'app: non contano nei lead">Prove</th>
                  <th :class="[th, 'text-right']" title="Stesso modulo inviato di nuovo entro 10 minuti: non salvato">Doppioni</th>
                  <th :class="[th, 'text-right']" title="Oltre 5 invii in 10 minuti dalla stessa connessione">Bloccati</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in data.leads.rows" :key="row.page_id ?? 0" class="hover:bg-gray-50">
                  <td :class="td">{{ row.company || 'Senza azienda' }}</td>
                  <td :class="td">
                    <router-link v-if="row.page_id && row.page_title" :to="`/editor/${row.page_id}`" class="text-primary-600 hover:underline">{{ row.page_title }}</router-link>
                    <span v-else class="text-gray-500 italic">{{ row.page_id ? `Pagina #${row.page_id} eliminata` : 'Pagina eliminata' }}</span>
                  </td>
                  <td :class="[td, 'text-right tabular-nums font-medium text-gray-900']">{{ row.leads }}</td>
                  <td :class="[td, 'text-xs']">
                    <span v-for="site in row.sites" :key="site.host" class="block whitespace-nowrap">
                      {{ site.host || 'sito non comunicato' }}<template v-if="row.sites.length > 1"> ({{ site.count }})</template>
                    </span>
                  </td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.preview || '' }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.duplicates || '' }}</td>
                  <td :class="[td, 'text-right tabular-nums']">{{ row.throttled || '' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Come si legge -->
        <section class="rounded-lg bg-gray-50 p-4 text-sm text-gray-600 space-y-2">
          <h3 class="font-medium text-gray-900">Come si legge</h3>
          <p>
            Una <strong>sessione</strong> è un accesso con email e password: dura finché l'utente esce con «Esci» o
            finché scade l'accesso (12 ore, 30 giorni con «Ricordami»). Chiudere il browser non la chiude.
          </p>
          <ul class="list-disc pl-5 space-y-1">
            <li><strong>App aperta</strong>: attività negli ultimi {{ data.app_open_minutes }} minuti. Con una schermata dell'app aperta e la finestra visibile il browser dà un segnale ogni {{ data.presence_minutes }} minuti.</li>
            <li><strong>Aperta, inattiva</strong>: nessuna attività recente, ma l'accesso non è scaduto: rientrando l'utente riprende da dove era.</li>
            <li><strong>Uscito</strong>: ha usato «Esci».</li>
            <li><strong>Scaduta</strong>: l'accesso è scaduto; la sessione finisce all'ultima attività.</li>
          </ul>
          <p>
            La <strong>durata</strong> va dall'entrata (da mezzanotte per le sessioni iniziate ieri) all'uscita o
            all'ultima attività, registrata al massimo una volta al minuto. Il tempo nell'app di una persona non conta
            due volte le sessioni aperte insieme su più browser.
          </p>
          <p>
            Le <strong>operazioni</strong> sono le richieste riuscite che cambiano qualcosa (salvataggi, creazioni,
            eliminazioni, pubblicazioni, export, download), prese dal registro attività; accesso e uscita esclusi, i
            salvataggi automatici dell'editor contano uno ogni 10 minuti. Le <strong>consultazioni</strong> sono le
            letture (elenchi, dettagli, schede aperte). Restano fuori le azioni senza utente: moduli inviati dai siti e script.
          </p>
          <p>
            I <strong>lead</strong> sono quelli arrivati da mezzanotte, senza le prove fatte dall'anteprima dell'app.
          </p>
        </section>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, h } from 'vue'
import { useAuditStore } from '../../stores/auditStore'

/**
 * La giornata (solo admin): accessi, sessioni, operazioni e lead da mezzanotte.
 * Si carica all'apertura e con «Aggiorna», senza aggiornamento automatico.
 */
const auditStore = useAuditStore()
const data = ref(null)
const loading = ref(false)
const error = ref('')

const th = 'px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap'
const td = 'px-3 py-2 text-sm text-gray-700 align-top'

const s = computed(() => data.value?.summary || {})

const leadNote = computed(() => {
  const l = data.value?.leads
  if (!l) return ''
  return [
    l.preview ? plural(l.preview, 'prova', 'prove') + " dall'anteprima" : '',
    l.duplicates ? plural(l.duplicates, 'doppione', 'doppioni') : '',
    l.throttled ? plural(l.throttled, 'invio bloccato', 'invii bloccati') : ''
  ].filter(Boolean).join(' · ')
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    data.value = await auditStore.fetchDay()
  } catch (e) {
    error.value = 'Impossibile caricare la giornata'
  } finally {
    loading.value = false
  }
}

onMounted(load)

function plural(n, one, many) {
  return `${n ?? 0} ${n === 1 ? one : many}`
}

/** "14:05", "ieri 22:10" o "01/12 09:00" rispetto al giorno del server */
function when(value) {
  if (!value) return '—'
  const day = String(value).slice(0, 10)
  const today = data.value.now.slice(0, 10)
  if (day === today) return clock(value)
  const yesterday = new Date(today + 'T12:00:00')
  yesterday.setDate(yesterday.getDate() - 1)
  if (day === yesterday.toLocaleDateString('sv-SE')) return `ieri ${clock(value)}`
  return `${day.slice(8, 10)}/${day.slice(5, 7)} ${clock(value)}`
}

function clock(value) {
  return String(value).slice(11, 16)
}

function duration(seconds) {
  const minutes = Math.floor((seconds || 0) / 60)
  if (minutes < 1) return 'meno di 1 min'
  const hours = Math.floor(minutes / 60)
  if (!hours) return `${minutes} min`
  return `${hours} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`
}

// Stato della sessione: pallino e testo, mai solo il colore
const STATUS = {
  active: { label: 'App aperta', dot: 'bg-green-500', text: 'text-green-800 bg-green-50' },
  idle: { label: 'Aperta, inattiva', dot: 'bg-amber-500', text: 'text-amber-800 bg-amber-50' },
  ended: { label: 'Uscito', dot: 'bg-gray-400', text: 'text-gray-700 bg-gray-100' },
  expired: { label: 'Scaduta', dot: 'bg-gray-300', text: 'text-gray-600 bg-gray-50' }
}

const StatusBadge = (props) => {
  const status = STATUS[props.status] || STATUS.ended
  return h('span', { class: `inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs font-medium whitespace-nowrap ${status.text}` }, [
    h('span', { class: `w-1.5 h-1.5 rounded-full ${status.dot}` }),
    status.label
  ])
}
StatusBadge.props = ['status']
</script>
