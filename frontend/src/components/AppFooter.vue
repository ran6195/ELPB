<template>
  <!-- Footer comune agli strumenti Edysma (login e schermate con la barra di navigazione) -->
  <footer class="py-6 text-center">
    <img :src="logoUrl" alt="Edysma" class="mx-auto h-10 w-auto" width="92" height="40" />
    <p class="mt-1 px-4 text-sm text-gray-600">
      Tutti i diritti riservati · Sistema realizzato da
      <a href="https://www.edysma.com" target="_blank" rel="noopener" class="text-blue-600 hover:text-blue-700 hover:underline">Edysma</a>
    </p>
  </footer>
</template>

<script setup>
import logoUrl from '../assets/edysma-logo.svg'
</script>
