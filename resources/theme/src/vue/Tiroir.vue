<script setup lang="ts">
import { useId, useTemplateRef } from 'vue';
import { utiliserDialogueNatif } from './dialogue-natif';
import Pictogramme from './Pictogramme.vue';
import type { OrigineFermetureModale } from './types';
const props = withDefaults(
  defineProps<{
    titre: string;
    fermable?: boolean;
    libelleFermer?: string;
    avantFermeture?: (origine: OrigineFermetureModale) => boolean;
  }>(),
  { fermable: true, libelleFermer: 'Fermer' },
);
const ouvert = defineModel<boolean>('ouvert', { default: false });
const dialogue = useTemplateRef<HTMLDialogElement>('dialogue');
const idTitre = useId();
const { demanderFermeture, surFermeture, surAnnulation, surEchap, surAppui, surClic } =
  utiliserDialogueNatif({
    ouvert,
    dialogue,
    fermable: () => props.fermable,
    avantFermeture: () => props.avantFermeture,
  });
</script>
<template>
  <dialog
    ref="dialogue"
    class="rk-modale rk-tiroir"
    role="dialog"
    aria-modal="true"
    :aria-labelledby="idTitre"
    @close="surFermeture"
    @cancel="surAnnulation"
    @keydown.esc="surEchap"
    @mousedown="surAppui"
    @click="surClic"
  >
    <header class="rk-modale-entete">
      <h2
        :id="idTitre"
        class="rk-modale-titre"
      >
        <slot name="titre">{{ titre }}</slot>
      </h2>
      <div
        v-if="$slots['entete-actions']"
        class="rk-modale-entete-actions"
      >
        <slot name="entete-actions" />
      </div>
      <button
        v-if="fermable"
        type="button"
        class="rk-bouton-icone"
        :aria-label="libelleFermer"
        @click="demanderFermeture('bouton')"
      >
        <Pictogramme nom="fermer" />
      </button>
    </header>
    <div class="rk-modale-corps"><slot /></div>
    <footer
      v-if="$slots.pied"
      class="rk-modale-pied"
    >
      <slot name="pied" />
    </footer>
  </dialog>
</template>
