<script setup lang="ts">
withDefaults(defineProps<{ presse: boolean; compte?: number; desactive?: boolean }>(), { desactive: false });
const emit = defineEmits<{ click: [evenement: MouseEvent] }>();
</script>
<template>
  <button type="button" class="rk-puce" :aria-pressed="presse" :disabled="desactive" @click="!desactive && emit('click', $event)">
    <slot /><span v-if="compte !== undefined" class="rk-puce-compte">{{ compte }}</span>
  </button>
</template>
