<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Pictogramme from './Pictogramme.vue';

/**
 * Pavé numérique pour un code (PIN, verrou). Saisie au pavé ou au clavier ; `complet(code)` part à la dernière position.
 * Le parent appelle `echec()` (secousse, vibration, remise à zéro) ou `reinitialiser()` via la référence du composant.
 */
const props = withDefaults(defineProps<{
  longueur?: number | undefined;
  desactive?: boolean | undefined;
  libelle?: string | undefined;
  /** Nom accessible de la touche qui efface le dernier chiffre. */
  libelleEffacer?: string | undefined;
  /** Annonce `aria-live` de la progression. */
  libelleSaisie?: ((saisis: number, total: number) => string) | undefined;
}>(), {
  longueur: 6,
  desactive: false,
  libelle: undefined,
  libelleEffacer: 'Effacer le dernier chiffre',
  libelleSaisie: (s: number, t: number) => `${s} chiffre${s > 1 ? 's' : ''} saisi${s > 1 ? 's' : ''} sur ${t}`,
});
const emit = defineEmits<{ complet: [code: string] }>();

const chiffres = ref('');
const secoue = ref(false);
let minuteur: ReturnType<typeof setTimeout> | undefined;

const nom = computed(() => props.libelle ?? `Code à ${props.longueur} chiffres`);

function ajouter(c: string): void {
  if (props.desactive || chiffres.value.length >= props.longueur) return;
  chiffres.value += c;
  if (chiffres.value.length === props.longueur) emit('complet', chiffres.value);
}

function effacer(): void {
  if (props.desactive) return;
  chiffres.value = chiffres.value.slice(0, -1);
}

function reinitialiser(): void {
  chiffres.value = '';
}

/** Erreur de saisie : vibration discrète si disponible, secousse, saisie remise à zéro. */
function echec(): void {
  navigator.vibrate?.([60, 40, 60]);
  secoue.value = true;
  chiffres.value = '';
  clearTimeout(minuteur);
  minuteur = setTimeout(() => (secoue.value = false), 400);
}

function surTouche(e: KeyboardEvent): void {
  const cible = e.target;
  if (cible instanceof HTMLElement && (cible.tagName === 'INPUT' || cible.tagName === 'TEXTAREA')) return;
  if (e.metaKey || e.ctrlKey || e.altKey) return;
  if (/^\d$/.test(e.key)) ajouter(e.key);
  else if (e.key === 'Backspace') effacer();
}

onMounted(() => window.addEventListener('keydown', surTouche));
onBeforeUnmount(() => {
  window.removeEventListener('keydown', surTouche);
  clearTimeout(minuteur);
});

defineExpose({ reinitialiser, echec });

const CHIFFRES = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];
</script>

<template>
  <div class="rk-pave" role="group" :aria-label="nom">
    <div class="rk-pave-points" :class="{ 'rk-secousse': secoue }" aria-hidden="true">
      <span v-for="i in longueur" :key="i" class="rk-pave-point" :data-point="i <= chiffres.length ? 'plein' : 'vide'" />
    </div>
    <p class="rk-sr" aria-live="polite">{{ libelleSaisie(chiffres.length, longueur) }}</p>
    <div class="rk-pave-touches">
      <button v-for="c in CHIFFRES" :key="c" type="button" class="rk-pave-touche" :data-touche="c" :disabled="desactive" @click="ajouter(c)">{{ c }}</button>
      <span aria-hidden="true" />
      <button type="button" class="rk-pave-touche" data-touche="0" :disabled="desactive" @click="ajouter('0')">0</button>
      <button type="button" class="rk-pave-touche rk-pave-efface" data-touche="effacer" :aria-label="libelleEffacer" :disabled="desactive" @click="effacer">
        <Pictogramme nom="efface" />
      </button>
    </div>
  </div>
</template>
