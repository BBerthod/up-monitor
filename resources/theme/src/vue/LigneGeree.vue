<script setup lang="ts">
import { ref } from 'vue';
import Bouton from './Bouton.vue';
import MenuActions from './MenuActions.vue';
/** Ligne d'une `ListeGeree` : identité, texte secondaire et slots `prefixe`, `action`, `menu`. */
withDefaults(defineProps<{
  titre: string;
  meta?: string | undefined;
  /** Nom accessible du bouton et du menu d'actions. */
  libellePlusActions?: string | undefined;
}>(), { libellePlusActions: 'Plus d\'actions' });
const ancre = ref<HTMLSpanElement | null>(null);
const ouvert = ref(false);
</script>
<template>
  <li class="rk-ligne-geree">
    <div v-if="$slots.prefixe" class="rk-ligne-geree-prefixe"><slot name="prefixe" /></div>
    <div class="rk-ligne-geree-texte"><span class="rk-ligne-geree-titre">{{ titre }}</span><p v-if="meta" class="rk-ligne-geree-meta">{{ meta }}</p></div>
    <div v-if="$slots.action || $slots.menu" class="rk-ligne-geree-actions">
      <div v-if="$slots.action" class="rk-ligne-geree-action"><slot name="action" /></div>
      <span v-if="$slots.menu" ref="ancre" class="rk-ligne-geree-menu"><Bouton variante="discret" :aria-label="libellePlusActions" aria-haspopup="menu" :aria-expanded="ouvert" @click="ouvert = !ouvert">…</Bouton></span>
    </div>
    <template v-if="$slots.menu">
      <MenuActions :ouvert="ouvert" :ancre="ancre?.querySelector('button') ?? null" :libelle="libellePlusActions" @fermer="ouvert = false"><slot name="menu" /></MenuActions>
    </template>
  </li>
</template>
