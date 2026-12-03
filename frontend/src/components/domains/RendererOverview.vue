<template>
  <div class="bg-white rounded-lg shadow">
    <div class="px-6 py-4 border-b border-gray-200">
      <div class="flex items-center justify-between gap-3">
        <h2 class="text-lg font-medium text-gray-900">Renderer</h2>
        <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer select-none" title="Aggiorna la tabella ogni 4 secondi">
          <input v-model="live" type="checkbox" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
          <span class="flex items-center gap-1.5">
            Diretta
            <span v-if="live" class="w-1.5 h-1.5 rounded-full bg-green-500 animate-pulse"></span>
          </span>
        </label>
      </div>
      <p class="text-sm text-gray-500 mt-1">
        Per ogni pagina: domini associati, sito che la mostra, renderer e server. I renderer precedenti alla
        2.1 non comunicano il sito: si riconoscono dall'IP del server e vanno aggiornati.
        <template v-if="currentVersionsText">Ultime versioni: {{ currentVersionsText }}.</template>
      </p>
    </div>

    <div class="p-6 space-y-4">
      <div v-if="!loading && sites.length" class="flex flex-wrap items-center gap-3 text-sm">
        <span class="px-3 py-1.5 rounded-lg bg-gray-50 text-gray-700">{{ groups.length }} {{ groups.length === 1 ? 'pagina' : 'pagine' }}</span>
        <span v-if="withoutDomain" class="px-3 py-1.5 rounded-lg bg-amber-50 text-amber-800">{{ withoutDomain }} senza dominio associato</span>
        <span v-if="outdated" class="px-3 py-1.5 rounded-lg bg-amber-50 text-amber-800">{{ outdated }} con renderer da aggiornare</span>
        <span v-if="inactive" class="px-3 py-1.5 rounded-lg bg-gray-50 text-gray-500" :title="`Nessuna richiesta da un sito da più di ${INACTIVE_DAYS} giorni`">{{ inactive }} {{ inactive === 1 ? 'inattiva' : 'inattive' }}</span>
        <button
          v-if="botCount"
          type="button"
          class="px-3 py-1.5 rounded-lg text-sm border"
          :class="showBots ? 'border-gray-400 bg-gray-100 text-gray-800' : 'border-gray-200 text-gray-500 hover:text-gray-700'"
          :title="'Bot, assistenti IA e strumenti che scaricano le pagine dall\'API: non sono renderer'"
          @click="showBots = !showBots"
        >
          {{ showBots ? 'Nascondi' : 'Mostra' }} richieste automatiche ({{ botCount }})
        </button>
        <select
          v-model="domainFilter"
          class="ml-auto px-3 py-1.5 border border-gray-300 rounded-lg text-sm max-w-[16rem]"
          title="Pagine associate al dominio o mostrate da quel sito (per i renderer vecchi anche dai siti dei contatti)"
        >
          <option value="">Tutti i domini</option>
          <option v-for="d in domainOptions" :key="d" :value="d">{{ d }}</option>
        </select>
        <select v-model="filter" class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
          <option value="all">Tutte le pagine</option>
          <option value="no-domain">Senza dominio associato</option>
          <option value="outdated">Renderer da aggiornare</option>
          <option value="active">Attive</option>
          <option value="inactive">Inattive (oltre {{ INACTIVE_DAYS }} giorni)</option>
        </select>
        <button
          type="button"
          class="bg-green-600 hover:bg-green-700 disabled:opacity-50 text-white px-4 py-1.5 rounded-lg text-sm font-medium whitespace-nowrap"
          :disabled="!filteredGroups.length"
          title="Esporta le righe mostrate, con il filtro attuale"
          @click="exportCsv"
        >
          Esporta CSV
        </button>
      </div>

      <div v-if="error" class="rounded-md bg-red-50 p-3 text-sm text-red-800">{{ error }}</div>

      <div v-if="loading" class="text-center py-8 text-gray-500">Caricamento...</div>
      <div v-else-if="!sites.length" class="text-center py-8 text-gray-500">
        Nessun accesso registrato: il registro si riempie man mano che i siti mostrano le pagine.
      </div>
      <div v-else-if="!filteredGroups.length" class="text-center py-8 text-gray-500">Nessuna pagina corrisponde al filtro.</div>
      <div v-else class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-100">
            <tr>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Pagina</th>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Proprietario</th>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Domini</th>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Sito</th>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Renderer e server</th>
              <th class="px-3 py-2 text-left text-[12.5px] font-semibold text-gray-500 whitespace-nowrap">Richieste</th>
            </tr>
          </thead>
          <tbody
            v-for="group in filteredGroups"
            :key="group.page.id"
            class="bg-white divide-y divide-gray-100 border-t border-gray-200"
            :class="{ 'opacity-60 hover:opacity-100 transition-opacity': isInactive(group) }"
          >
            <tr
              v-for="(row, i) in group.rows"
              :key="rowKey(row)"
              :class="freshKeys.has(rowKey(row)) ? 'bg-green-50' : 'hover:bg-gray-50'"
              class="transition-colors duration-700"
            >
              <template v-if="i === 0">
                <td :rowspan="group.rows.length" class="px-3 py-2 text-sm align-top min-w-[11rem] max-w-[15rem]">
                  <router-link :to="`/editor/${group.page.id}`" class="block truncate font-medium text-primary-600 hover:underline" :title="group.page.title">{{ group.page.title }}</router-link>
                  <span class="flex gap-1 text-xs text-gray-400 whitespace-nowrap">
                    <span class="font-mono truncate" :title="group.page.slug">#{{ group.page.id }} · {{ group.page.slug }}</span>
                    <span class="text-gray-500">· {{ group.hits }} {{ group.hits === 1 ? 'richiesta' : 'richieste' }}</span>
                  </span>
                  <span
                    v-if="isInactive(group)"
                    class="inline-block mt-0.5 px-1.5 py-0.5 rounded text-xs bg-gray-100 text-gray-500"
                    :title="`Ultima richiesta da un sito: ${group.lastSeen}`"
                  >inattiva da {{ inactiveDays(group) }} giorni</span>
                </td>
                <td :rowspan="group.rows.length" class="px-3 py-2 text-sm align-top max-w-[11rem]">
                  <span class="block truncate text-gray-700" :title="group.page.owner">{{ group.page.owner || '—' }}</span>
                  <span class="block truncate text-xs text-gray-500" :title="group.page.company">{{ group.page.company || 'Senza azienda' }}</span>
                </td>
                <td :rowspan="group.rows.length" class="px-3 py-2 text-sm align-top max-w-[12rem]">
                  <span v-for="d in group.domains" :key="d" class="block truncate text-gray-700" :title="d">{{ d }}</span>
                  <span v-if="!group.domains.length" class="px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">nessuno</span>
                </td>
              </template>
              <td class="px-3 py-2 text-sm align-top min-w-[12rem] max-w-[16rem]">
                <template v-if="row.host">
                  <span class="text-gray-900 [overflow-wrap:anywhere]">{{ row.display_host }}</span>
                  <span
                    v-if="group.domains.length && !row.associated"
                    class="ml-1 px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800 whitespace-nowrap"
                    title="Il sito non è tra i domini associati alla pagina"
                  >non associato</span>
                </template>
                <template v-else>
                  <span class="text-gray-500 italic">non comunicato</span>
                  <span v-if="row.lead_hosts.length" class="block text-xs text-gray-500">
                    Contatti da:
                    <span v-for="(h, k) in row.lead_hosts" :key="h" class="inline-block text-gray-700 whitespace-nowrap">{{ h }}{{ k < row.lead_hosts.length - 1 ? ',' : '' }}&nbsp;</span>
                  </span>
                </template>
              </td>
              <td class="px-3 py-2 text-sm whitespace-nowrap align-top">
                <span class="text-gray-700">{{ rendererLabel(row) }}</span>
                <span
                  v-if="row.outdated"
                  class="ml-1 px-1.5 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800"
                >da aggiornare</span>
                <span class="block text-xs text-gray-500 font-mono">{{ row.ip || '—' }}</span>
              </td>
              <td class="px-3 py-2 text-sm text-gray-500 align-top">
                <span class="text-gray-700">{{ row.hits }}</span>
                <span v-if="mergedHits(row)" class="block text-xs text-gray-400 min-w-[4rem]" title="Richieste fatte prima dell'aggiornamento del renderer (stessa pagina e stesso IP del server)">
                  di cui {{ mergedHits(row) }} prima
                </span>
                <span class="block text-xs whitespace-nowrap" :title="row.last_seen_at">{{ timeAgo(row.last_seen_at, now) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useDomainStore } from '../../stores/domainStore'
import { rendererLabel, timeAgo } from '../../utils/renderers'

/**
 * Registro dei renderer per pagina (renderer_hits): quale sito mostra ogni pagina,
 * se la pagina ha domini associati e quali renderer vanno aggiornati.
 * Diretta ogni 4 secondi come il registro attività: arrivano solo le righe con accessi
 * nuovi, che restano evidenziate per qualche secondo.
 */
const domainStore = useDomainStore()

const loading = ref(true)
const error = ref('')
const rows = ref([])
const currentVersions = ref({})
const currentVersionsText = computed(() => Object.entries(currentVersions.value)
  .map(([renderer, version]) => rendererLabel({ renderer, version }))
  .join(' · '))
const filter = ref('all')
const showBots = ref(false)

const LIVE_INTERVAL = 4000
const FRESH_FOR = 15000
const LIVE_KEY = 'elpb.renderersLive'
const live = ref(readLivePreference())
const lastSeenAt = ref(null)
const freshKeys = ref(new Set())
const now = ref(Date.now())

// L'anteprima dell'applicazione non è un sito del cliente; bot e assistenti IA
// (richieste automatiche) si vedono solo a richiesta e non entrano nei conteggi
const botCount = computed(() => rows.value.filter(r => !r.is_app && r.is_bot).length)
const sites = computed(() => rows.value.filter(r => !r.is_app && (showBots.value || !r.is_bot)))

// Righe raggruppate per pagina: prima le pagine con più richieste (somma delle righe
// visibili), dentro ogni pagina i siti con più richieste; a parità titolo e sito
const groups = computed(() => {
  const byPage = new Map()
  for (const row of sites.value) {
    if (!byPage.has(row.page.id)) {
      byPage.set(row.page.id, { page: row.page, domains: row.domains, rows: [], hits: 0 })
    }
    const group = byPage.get(row.page.id)
    group.rows.push(row)
    group.hits += row.hits
  }
  const list = [...byPage.values()]
  for (const group of list) {
    group.rows.sort((a, b) => b.hits - a.hits || a.host.localeCompare(b.host))
    // Ultima richiesta di un renderer vero (le richieste automatiche non contano)
    const real = group.rows.filter(r => !r.is_bot)
    group.lastSeen = (real.length ? real : group.rows)
      .map(r => r.last_seen_at || '')
      .reduce((max, value) => (value > max ? value : max), '') || null
  }
  return list.sort((a, b) => b.hits - a.hits || a.page.title.localeCompare(b.page.title, 'it'))
})

// Conteggi solo sui renderer veri, anche quando i bot sono visibili
const realGroups = computed(() => groups.value.filter(g => g.rows.some(r => !r.is_bot)))
const withoutDomain = computed(() => realGroups.value.filter(g => !g.domains.length).length)
const outdated = computed(() => realGroups.value.filter(g => g.rows.some(r => r.outdated)).length)
const inactive = computed(() => realGroups.value.filter(isInactive).length)

// Pagina inattiva: nessun sito la richiede da più di INACTIVE_DAYS giorni
const INACTIVE_DAYS = 30
const DAY_MS = 24 * 60 * 60 * 1000
function lastSeenMs(group) {
  return group.lastSeen ? new Date(group.lastSeen.replace(' ', 'T')).getTime() : NaN
}
function isInactive(group) {
  const ms = lastSeenMs(group)
  return !Number.isNaN(ms) && now.value - ms > INACTIVE_DAYS * DAY_MS
}
function inactiveDays(group) {
  return Math.floor((now.value - lastSeenMs(group)) / DAY_MS)
}

// Domini di una pagina: associati, siti che la mostrano e, per i renderer vecchi
// che non comunicano il sito, siti da cui sono arrivati i contatti
function groupDomains(group) {
  const set = new Set(group.domains)
  for (const row of group.rows) {
    if (row.host) set.add(row.display_host)
    for (const h of row.lead_hosts || []) set.add(h)
  }
  return set
}

const domainOptions = computed(() => {
  const all = new Set()
  for (const group of groups.value) groupDomains(group).forEach(d => all.add(d))
  return [...all].sort((a, b) => a.localeCompare(b, 'it'))
})

// Filtro per dominio: si vede tutta la pagina (tutti i siti che la mostrano)
const domainFilter = ref('')

const filteredGroups = computed(() => {
  let list = groups.value
  if (domainFilter.value) list = list.filter(g => groupDomains(g).has(domainFilter.value))
  if (filter.value === 'no-domain') return list.filter(g => !g.domains.length)
  if (filter.value === 'outdated') return list.filter(g => g.rows.some(r => r.outdated))
  if (filter.value === 'active') return list.filter(g => !isInactive(g))
  if (filter.value === 'inactive') return list.filter(isInactive)
  return list
})

// Valori che Excel interpreterebbe come formule vengono resi testo
function csvCell(value) {
  let text = value == null ? '' : String(value)
  if (/^[=+\-@\t\r]/.test(text)) text = `'${text}`
  return `"${text.replace(/"/g, '""')}"`
}

// Una riga per pagina e sito, come la tabella (filtro e richieste automatiche compresi);
// separatore ";" come l'export del registro attività, per Excel in italiano
function exportCsv() {
  const headers = [
    'ID pagina', 'Pagina', 'Slug', 'Proprietario', 'Azienda', 'Domini associati',
    'Sito che la mostra', 'Sito associato', 'Contatti da', 'Renderer', 'Da aggiornare',
    'Server', 'Richieste', 'Ultimo accesso', `Pagina inattiva (oltre ${INACTIVE_DAYS} giorni)`
  ]
  const lines = []
  for (const group of filteredGroups.value) {
    for (const row of group.rows) {
      lines.push([
        group.page.id,
        group.page.title,
        group.page.slug,
        group.page.owner || '',
        group.page.company || 'Senza azienda',
        group.domains.join(', '),
        row.host ? row.display_host : 'non comunicato',
        row.host && group.domains.length ? (row.associated ? 'sì' : 'no') : '',
        row.host ? '' : (row.lead_hosts || []).join(', '),
        rendererLabel(row),
        row.outdated ? 'sì' : 'no',
        row.ip || '',
        row.hits,
        row.last_seen_at || '',
        isInactive(group) ? 'sì' : 'no'
      ])
    }
  }

  const csv = [headers, ...lines].map(cells => cells.map(csvCell).join(';')).join('\r\n')
  const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8;' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `renderer_${new Date().toISOString().split('T')[0]}.csv`
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

// Chiave di una riga: pagina, sito, renderer e IP (come l'indice univoco di renderer_hits)
const rowKey = (row) => `${row.page.id}|${row.host}|${row.renderer}|${row.ip}`

// Richieste del renderer vecchio confluite nella riga aggiornata (stessa pagina e IP)
const mergedHits = (row) => (row.merged || []).reduce((sum, m) => sum + m.hits, 0)

// --- Diretta -------------------------------------------------------------
let liveTimer = null
let polling = false

async function pollUpdates() {
  now.value = Date.now()
  if (!live.value || loading.value || polling || document.hidden || !lastSeenAt.value) return
  polling = true
  try {
    const result = await domainStore.fetchRendererUpdates(lastSeenAt.value)
    lastSeenAt.value = result.last_seen_at || lastSeenAt.value
    // Righe dello stesso secondo dell'ultimo giro tornano uguali: si evidenziano solo i cambi
    const byKey = new Map(rows.value.map(row => [rowKey(row), row]))
    const changed = result.data.filter(row => {
      const known = byKey.get(rowKey(row))
      return !known || known.hits !== row.hits || known.last_seen_at !== row.last_seen_at
    })
    if (changed.length) {
      for (const row of changed) {
        // La riga del renderer vecchio ora è dentro quella aggiornata
        for (const m of row.merged || []) byKey.delete(rowKey({ ...m, page: row.page }))
        byKey.set(rowKey(row), row)
      }
      rows.value = [...byKey.values()] // l'ordine lo decide groups
      markFresh(changed.map(rowKey))
    }
  } catch (e) {
    // La diretta riprova al giro successivo
  } finally {
    polling = false
  }
}

function markFresh(keys) {
  freshKeys.value = new Set([...freshKeys.value, ...keys])
  setTimeout(() => {
    const next = new Set(freshKeys.value)
    keys.forEach(key => next.delete(key))
    freshKeys.value = next
  }, FRESH_FOR)
}

function readLivePreference() {
  try {
    return localStorage.getItem(LIVE_KEY) !== '0'
  } catch (e) {
    return true
  }
}

watch(live, (value) => {
  try {
    localStorage.setItem(LIVE_KEY, value ? '1' : '0')
  } catch (e) {
    // Preferenza non salvata: resta per questa visita
  }
})

onMounted(async () => {
  try {
    const result = await domainStore.fetchRenderers()
    rows.value = result.data
    currentVersions.value = result.current_versions || {}
    // Senza accessi registrati la diretta parte da adesso (ora del database: italiana)
    lastSeenAt.value = result.last_seen_at || databaseNow()
  } catch (e) {
    error.value = 'Impossibile caricare il registro dei renderer'
  } finally {
    loading.value = false
  }
  liveTimer = setInterval(pollUpdates, LIVE_INTERVAL)
})

onUnmounted(() => {
  clearInterval(liveTimer)
})

/** Adesso nel formato del database, ora italiana: "2026-10-28 15:30:00" */
function databaseNow() {
  return new Date().toLocaleString('sv-SE', { timeZone: 'Europe/Rome' })
}
</script>
