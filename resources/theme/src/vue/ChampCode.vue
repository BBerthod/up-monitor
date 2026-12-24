<script setup lang="ts">
import { computed, nextTick, onMounted, useId } from 'vue';
import { borner, chiffres, ecrire, etiquetteCase, lireSaisie, retirer } from '../charte/champ-code';

/**
 * Code à usage unique en `longueur` cases (6 par défaut) : vérification d'adresse, double authentification. `v-model` porte les chiffres saisis.
 * Les cases forment un groupe nommé par `libelle` ; chacune s'annonce par `libelleCase` (`{n}` rang, `{total}` nombre de cases).
 * Seule la première case porte `autocomplete="one-time-code"`. Un collage ou une saisie semi-automatique se répartit à partir de la case active.
 * `complet(code)` part quand toutes les cases sont remplies.
 */
const props = withDefaults(defineProps<{
  libelle: string;
  longueur?: number;
  erreur?: string | undefined;
  desactive?: boolean | undefined;
  libelleCase?: string;
  /** Place le focus sur la première case au montage. */
  autofocus?: boolean | undefined;
}>(), { longueur: 6, libelleCase: 'Chiffre {n} sur {total}' });
const emit = defineEmits<{ complet: [code: string] }>();
const valeur = defineModel<string>({ default: '' });

const identifiant = `code-${useId()}`;
const total = computed(() => borner(props.longueur));
const cases: (HTMLInputElement | null)[] = [];

function focaliser(index: number): void {
  void nextTick(() => cases[index]?.focus());
}

function appliquer(nouvelle: string, focus: number): void {
  const ancienne = valeur.value;
  valeur.value = nouvelle;
  if (nouvelle !== ancienne && nouvelle.length === total.value) emit('complet', nouvelle);
  focaliser(focus);
}

function saisir(index: number, e: Event): void {
  const cible = e.target as HTMLInputElement;
  const brut = cible.value;
  const ancien = valeur.value[index] ?? '';
  const texte = lireSaisie(brut, ancien);
  if (brut === '' && ancien !== '') appliquer(retirer(valeur.value, index), index);
  else if (texte !== '') {
    const suite = ecrire(valeur.value, index, texte, total.value);
    appliquer(suite.valeur, suite.focus);
  }
  // Une saisie refusée (lettre) ou identique ne change pas le modèle : la case reprend son chiffre.
  cible.value = valeur.value[index] ?? '';
}

function coller(index: number, e: ClipboardEvent): void {
  e.preventDefault();
  const texte = chiffres(e.clipboardData?.getData('text') ?? '');
  if (texte === '') return;
  const suite = ecrire(valeur.value, index, texte, total.value);
  appliquer(suite.valeur, suite.focus);
}

function touche(index: number, e: KeyboardEvent): void {
  if (e.metaKey || e.ctrlKey || e.altKey) return;
  const present = index < valeur.value.length;
  if (e.key === 'Backspace') {
    if (present) { e.preventDefault(); appliquer(retirer(valeur.value, index), index); }
    else if (index > 0) { e.preventDefault(); appliquer(retirer(valeur.value, index - 1), index - 1); }
  } else if (e.key === 'Delete' && present) {
    e.preventDefault();
    appliquer(retirer(valeur.value, index), index);
  } else if (e.key === 'ArrowLeft' && index > 0) {
    e.preventDefault();
    focaliser(index - 1);
  } else if (e.key === 'ArrowRight' && index < total.value - 1) {
    e.preventDefault();
    focaliser(index + 1);
  }
}

onMounted(() => { if (props.autofocus) focaliser(0); });
</script>

<template>
  <div class="rk-champ rk-code" role="group" :aria-labelledby="`${identifiant}-libelle`" :aria-describedby="erreur ? `${identifiant}-erreur` : undefined">
    <span :id="`${identifiant}-libelle`" class="rk-champ-libelle">{{ libelle }}</span>
    <div class="rk-code-cases">
      <input
        v-for="rang in total"
        :key="rang"
        :ref="(el) => { cases[rang - 1] = el as HTMLInputElement | null; }"
        type="text"
        inputmode="numeric"
        pattern="[0-9]*"
        :autocomplete="rang === 1 ? 'one-time-code' : 'off'"
        autocapitalize="off"
        spellcheck="false"
        class="rk-saisie rk-code-case"
        :value="valeur[rang - 1] ?? ''"
        :disabled="desactive"
        :aria-label="etiquetteCase(libelleCase, rang, total)"
        :aria-invalid="erreur ? true : undefined"
        @input="saisir(rang - 1, $event)"
        @paste="coller(rang - 1, $event)"
        @keydown="touche(rang - 1, $event)"
        @focus="($event.target as HTMLInputElement).select()"
      />
    </div>
    <p v-if="erreur" :id="`${identifiant}-erreur`" class="rk-champ-erreur" role="alert">{{ erreur }}</p>
  </div>
</template>
