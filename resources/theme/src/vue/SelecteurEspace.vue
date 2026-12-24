<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import Pictogramme from './Pictogramme.vue';
import type { OptionEspace } from './types';

/**
 * Sélecteur d'espace de travail. `segments` : quelques choix en segments, état dans `aria-pressed`, cliquer le segment actif revient à « tout » (valeur vide).
 * `liste` : liste déroulante, avec un champ de filtre si `recherche`. `compact` : déclencheur réduit à une icône (menu replié), la liste s'ouvre à côté.
 * La mémorisation du choix reste à l'application.
 */
const props = withDefaults(
  defineProps<{
    options: OptionEspace[];
    mode?: 'segments' | 'liste' | undefined;
    recherche?: boolean | undefined;
    /** Champ de filtre : `auto` l'affiche au-delà de 8 options ; `recherche` le force. */
    filtre?: boolean | 'auto' | undefined;
    compact?: boolean | undefined;
    libelle?: string | undefined;
    libelleTout?: string | undefined;
    libelleRecherche?: string | undefined;
    libelleVide?: string | undefined;
  }>(),
  {
    mode: 'segments',
    recherche: false,
    filtre: 'auto',
    compact: false,
    libelle: 'Espace',
    libelleTout: 'Tout',
    libelleRecherche: 'Filtrer…',
    libelleVide: 'Aucun résultat',
  },
);
const valeur = defineModel<string>({ default: '' });

const SEUIL_FILTRE = 8;

const ouvert = ref(false);
const saisie = ref('');
const avecFiltre = computed(() => props.recherche || props.filtre === true || (props.filtre === 'auto' && props.options.length > SEUIL_FILTRE));
const racine = ref<HTMLElement | null>(null);
const champ = ref<HTMLInputElement | null>(null);
const idListe = `espace-${useId()}`;

const filtrees = computed(() => {
  const q = saisie.value.trim().toLowerCase();
  return q === '' ? props.options : props.options.filter((o) => o.libelle.toLowerCase().includes(q) || (o.secondaire?.toLowerCase().includes(q) ?? false));
});
const libelleCourant = computed(() => props.options.find((o) => o.valeur === valeur.value)?.libelle ?? props.libelleTout);

function choisir(v: string): void {
  valeur.value = v;
  fermer();
}
function basculerSegment(v: string): void {
  valeur.value = valeur.value === v ? '' : v;
}
async function ouvrir(): Promise<void> {
  ouvert.value = true;
  saisie.value = '';
  await nextTick();
  (champ.value ?? racine.value?.querySelector<HTMLElement>('[role="option"]'))?.focus();
}
function fermer(): void {
  if (!ouvert.value) return;
  ouvert.value = false;
  racine.value?.querySelector<HTMLElement>('[aria-haspopup]')?.focus();
}
function surTouche(e: KeyboardEvent): void {
  if (e.key === 'Escape') fermer();
}
/** Flèches, Début, Fin, Entrée (depuis le filtre : première option) et première lettre d'un libellé. */
function surClavier(e: KeyboardEvent): void {
  const elements = [...(racine.value?.querySelectorAll<HTMLElement>('input, [role="option"]') ?? [])];
  const options = elements.filter((el) => el.getAttribute('role') === 'option');
  const actif = document.activeElement as HTMLElement | null;
  const surFiltre = actif?.tagName === 'INPUT';
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    const i = actif ? elements.indexOf(actif) : -1;
    elements[Math.max(0, Math.min(elements.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))]?.focus();
  } else if ((e.key === 'Home' || e.key === 'End') && !surFiltre) {
    e.preventDefault();
    options[e.key === 'Home' ? 0 : options.length - 1]?.focus();
  } else if (e.key === 'Enter' && surFiltre) {
    e.preventDefault();
    const premiere = filtrees.value[0];
    if (premiere) choisir(premiere.valeur);
  } else if (e.key.length === 1 && !surFiltre && !e.ctrlKey && !e.metaKey && !e.altKey && e.key !== ' ') {
    const lettre = e.key.toLowerCase();
    const i = actif ? options.indexOf(actif) : -1;
    const suivantes = [...options.slice(i + 1), ...options.slice(0, i + 1)];
    const cible = suivantes.find((el) => (el.querySelector('.rk-espace-principal')?.textContent ?? '').trim().toLowerCase().startsWith(lettre));
    if (cible) {
      e.preventDefault();
      cible.focus();
    }
  }
}
function surClicExterieur(e: MouseEvent): void {
  if (ouvert.value && racine.value && !racine.value.contains(e.target as Node)) ouvert.value = false;
}

onMounted(() => {
  document.addEventListener('keydown', surTouche);
  document.addEventListener('mousedown', surClicExterieur);
});
onBeforeUnmount(() => {
  document.removeEventListener('keydown', surTouche);
  document.removeEventListener('mousedown', surClicExterieur);
});
</script>

<template>
  <div v-if="mode === 'segments'" role="group" :aria-label="libelle" class="selecteur-espace" :style="{ gridTemplateColumns: `repeat(${options.length}, minmax(0, 1fr))` }">
    <button v-for="o in options" :key="o.valeur" type="button" :aria-pressed="valeur === o.valeur" @click="basculerSegment(o.valeur)">{{ o.libelle }}</button>
  </div>

  <div v-else ref="racine" class="rk-espace">
    <button
      type="button"
      class="champ-recherche rk-espace-declencheur"
      :class="{ 'rk-espace-compact': compact }"
      aria-haspopup="listbox"
      :aria-expanded="ouvert"
      :aria-controls="ouvert ? idListe : undefined"
      :aria-label="compact ? `${libelle} : ${libelleCourant}` : libelle"
      :title="compact ? libelleCourant : undefined"
      @click="ouvert ? fermer() : ouvrir()"
    >
      <Pictogramme nom="globe" />
      <template v-if="!compact">
        <span class="rk-libelle">{{ libelleCourant }}</span>
        <Pictogramme nom="chevron" />
      </template>
    </button>
    <div v-if="ouvert" :id="idListe" class="rk-espace-liste" :class="{ 'rk-espace-liste-cote': compact }" @keydown="surClavier">
      <input v-if="avecFiltre" ref="champ" v-model="saisie" type="text" class="rk-espace-recherche" :placeholder="libelleRecherche" :aria-label="libelleRecherche" />
      <ul class="rk-espace-options" role="listbox" :aria-label="libelle">
        <li v-for="o in filtrees" :key="o.valeur" role="presentation">
          <button type="button" role="option" class="rk-espace-option" :aria-selected="valeur === o.valeur" @click="choisir(o.valeur)">
            <span v-if="o.pastille" class="rk-espace-pastille" :style="{ background: o.pastille }" aria-hidden="true" />
            <Pictogramme v-else-if="o.pictogramme" :nom="o.pictogramme" />
            <span class="rk-espace-texte">
              <span class="rk-espace-principal">{{ o.libelle }}</span>
              <span v-if="o.secondaire" class="rk-espace-secondaire">{{ o.secondaire }}</span>
            </span>
          </button>
        </li>
      </ul>
      <p v-if="filtrees.length === 0" class="rk-espace-vide" role="status">{{ libelleVide }}</p>
    </div>
  </div>
</template>
