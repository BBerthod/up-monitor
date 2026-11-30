<script setup lang="ts">
withDefaults(defineProps<{ ton?: 'succes' | 'alerte' | 'danger' | 'info' | 'neutre' | 'attenue'; point?: boolean }>(), { ton: 'neutre', point: false });
</script>
<template>
  <span class="rk-etiquette" :class="`rk-etiquette-${ton}`"><span v-if="point" class="rk-etiquette-point" aria-hidden="true" /><span class="rk-etiquette-texte"><slot /></span></span>
</template>
