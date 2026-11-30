<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue';
import LienRadiank from './LienRadiank.vue';
import Pictogramme from './Pictogramme.vue';
import { executerActionToast } from './toasts';
import type { Toast } from './types';

/** Une notification de `ZoneToasts` (interne, non exportée) : porte sa minuterie, suspendue au survol et au focus. */
const props = defineProps<{ toast: Toast; libelleFermer: string }>();
const emit = defineEmits<{ retirer: [id: number] }>();

let minuterie: ReturnType<typeof setTimeout> | undefined;
let reste = props.toast.duree;
let debut = 0;
let survol = false;
let focus = false;

function demarrer(): void {
  if (reste <= 0 || minuterie !== undefined) return;
  debut = Date.now();
  minuterie = setTimeout(() => emit('retirer', props.toast.id), reste);
}
function suspendre(): void {
  if (minuterie === undefined) return;
  clearTimeout(minuterie);
  minuterie = undefined;
  reste -= Date.now() - debut;
}
function reevaluer(): void {
  if (survol || focus) suspendre();
  else demarrer();
}
function surSurvol(actif: boolean): void {
  survol = actif;
  reevaluer();
}
function surFocus(actif: boolean): void {
  focus = actif;
  reevaluer();
}
function executerAction(): void {
  executerActionToast(props.toast.id);
}

onMounted(demarrer);
onBeforeUnmount(suspendre);
</script>

<template>
  <div
    class="rk-toast"
    :class="`rk-toast-${toast.etat}`"
    :role="toast.etat === 'erreur' ? 'alert' : 'status'"
    @mouseenter="surSurvol(true)"
    @mouseleave="surSurvol(false)"
    @focusin="surFocus(true)"
    @focusout="surFocus(false)"
  >
    <span class="rk-toast-icone"><Pictogramme :nom="toast.etat" /></span>
    <div v-if="toast.titre" class="rk-toast-corps">
      <p class="rk-toast-titre">{{ toast.titre }}</p>
      <p class="rk-toast-texte">{{ toast.message }}</p>
    </div>
    <p v-else class="rk-toast-texte">{{ toast.message }}</p>
    <template v-if="toast.action">
      <LienRadiank v-if="toast.action.href !== undefined" :href="toast.action.href" class="rk-bouton rk-bouton-discret rk-toast-action" @click="executerAction">{{ toast.action.libelle }}</LienRadiank>
      <button v-else type="button" class="rk-bouton rk-bouton-discret rk-toast-action" @click="executerAction">{{ toast.action.libelle }}</button>
    </template>
    <button type="button" class="rk-bouton-icone rk-toast-fermer" :aria-label="libelleFermer" @click="emit('retirer', toast.id)"><Pictogramme nom="fermer" /></button>
  </div>
</template>
