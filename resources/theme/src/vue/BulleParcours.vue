<script setup lang="ts">
import { ref, useId, watch, onMounted, onBeforeUnmount } from 'vue';
import { suivreParcours } from '../charte/suivre-parcours';

const props = withDefaults(
  defineProps<{
    anneau?: boolean;
    ouvert: boolean;
    cible: HTMLElement | null;
    titre: string;
    texte: string;
    etape: number;
    total: number;
  }>(),
  { anneau: true },
);
const emit = defineEmits<{ precedent: []; suivant: []; fermer: [] }>();
const bulle = ref<HTMLDivElement | null>(null);
const refAnneau = ref<HTMLDivElement | null>(null);
const id = `parcours-titre-${useId()}`;
let monte = false;
let suivi: ReturnType<typeof suivreParcours> | null = null;

function synchroniser() {
  if (!monte) return;
  if (!props.ouvert) {
    suivi?.arreter();
    suivi = null;
  } else if (bulle.value) {
    if (!suivi) {
      suivi = suivreParcours(bulle.value, () => ({
        cible: props.cible,
        anneau: refAnneau.value,
        etape: props.etape,
        fermer: () => emit('fermer'),
      }));
    } else suivi.actualiser();
  }
}

onMounted(() => {
  monte = true;
  synchroniser();
});
watch(
  () => [
    props.ouvert,
    props.cible,
    props.anneau,
    props.etape,
    props.titre,
    props.texte,
    props.total,
  ],
  synchroniser,
  { flush: 'post' },
);
onBeforeUnmount(() => {
  suivi?.arreter();
  suivi = null;
});
</script>

<template>
  <div
    v-if="ouvert"
    class="rk-parcours-conteneur"
  >
    <div
      v-if="anneau && cible"
      ref="refAnneau"
      class="rk-parcours-anneau"
      aria-hidden="true"
    />
    <div
      ref="bulle"
      class="rk-parcours"
      role="dialog"
      :aria-labelledby="id"
      tabindex="-1"
    >
      <div class="rk-parcours-contenu">
        <div class="rk-parcours-progression">
          <span aria-hidden="true">{{ etape }} sur {{ total }}</span>
          <span
            class="rk-parcours-segments"
            aria-hidden="true"
          >
            <i
              v-for="i in total"
              :key="i"
              :data-actif="i <= etape"
            />
          </span>
        </div>
        <p
          class="rk-sr"
          aria-live="polite"
          aria-atomic="true"
        >
          Étape {{ etape }} sur {{ total }} : {{ titre }}
        </p>
        <h2 :id="id">{{ titre }}</h2>
        <p>{{ texte }}</p>
        <div class="rk-parcours-actions">
          <button
            type="button"
            class="rk-bouton"
            :disabled="etape <= 1"
            @click="emit('precedent')"
          >
            Précédent
          </button>
          <button
            type="button"
            class="rk-bouton rk-bouton-primaire"
            @click="emit('suivant')"
          >
            {{ etape >= total ? 'Terminer' : 'Suivant' }}
          </button>
          <button
            type="button"
            class="rk-bouton rk-bouton-discret"
            @click="emit('fermer')"
          >
            Passer
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
