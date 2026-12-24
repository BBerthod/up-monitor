<script setup lang="ts">
/** Séparateur « ou » entre deux méthodes de connexion : un mot centré entre deux filets. Le mot est lu, le filet est décoratif. */
withDefaults(defineProps<{ libelle?: string }>(), { libelle: 'ou' });
</script>

<template>
  <div class="rk-separateur-ou"><span>{{ libelle }}</span></div>
</template>
