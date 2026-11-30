<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useAttrs, useId, watch } from 'vue';
import { annonceResultats, derniereActive, filtrerOptions, grouper, optionActive, premiereActive } from '../charte/combobox';
import Pictogramme from './Pictogramme.vue';
import type { OptionCombobox } from './types';

/**
 * Champ de saisie avec liste de suggestions : motif ARIA 1.2 « combobox avec liste et autocomplétion manuelle ». Le focus reste dans le champ,
 * `aria-activedescendant` désigne l'option active (annoncée `aria-selected`). La valeur choisie est celle de `v-model` ; le champ affiche son libellé.
 * Clavier : ↓ et ↑ ouvrent et déplacent (les désactivées sont sautées, la liste boucle), Début et Fin vont aux extrémités, Entrée choisit,
 * Échap ferme puis, une fois fermée, vide le champ et la valeur, Tab ferme sans choisir. Un clic hors du composant ferme.
 * Filtrage local par défaut (sous-chaîne sans casse ni accents) ; `filtrer` le remplace (`() => true` le coupe pour un filtrage serveur,
 * à côté de l'événement `recherche` et de `chargement`). Le nombre de résultats est annoncé dans une région `aria-live="polite"`.
 */
defineOptions({ inheritAttrs: false });
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript. Reprend `ChampProps` (./types), vérifié par tests/vue/props-locales.test.ts.
const props = withDefaults(
  defineProps<{
    libelle: string;
    /** Libellé gardé pour les lecteurs d'écran, retiré de l'affichage. */
    libelleMasque?: boolean | undefined;
    aide?: string | undefined;
    erreur?: string | undefined;
    facultatif?: boolean | undefined;
    desactive?: boolean | undefined;
    taille?: 's' | 'm' | undefined;
    options: OptionCombobox[];
    /** Texte du champ vide (`placeholder`). */
    indication?: string | undefined;
    /** Bouton « Effacer » : visible quand le champ porte une valeur ou une saisie. */
    effacable?: boolean | undefined;
    /** Texte quand aucune option ne correspond. */
    vide?: string | undefined;
    filtrer?: ((option: OptionCombobox, texte: string) => boolean) | undefined;
    /** Recherche en cours : « Recherche… » remplace le texte « vide » et est annoncé. */
    chargement?: boolean | undefined;
    /** Texte du repère `facultatif`. */
    libelleFacultatif?: string | undefined;
    /** Nom accessible du bouton « Effacer », construit depuis le libellé du champ. */
    libelleEffacer?: ((libelle: string) => string) | undefined;
    /** Texte de recherche en cours (visible et annoncé). */
    libelleRecherche?: string | undefined;
    /** Annonce du nombre de résultats (`aria-live`), quand il y en a au moins un. */
    libelleAnnonce?: ((nombre: number) => string) | undefined;
  }>(),
  { taille: 'm', vide: 'Aucun résultat', libelleFacultatif: '(facultatif)', libelleEffacer: (l: string) => `Effacer ${l}`, libelleRecherche: 'Recherche…', libelleAnnonce: undefined },
);
const valeur = defineModel<string>({ default: '' });
const emit = defineEmits<{ recherche: [texte: string] }>();
const attrs = useAttrs();
// `disabled` natif de l'appelant : attribut présent (`''`, `true`), sauf `false`.
const inactif = (): boolean => !!props.desactive || (attrs.disabled !== undefined && attrs.disabled !== null && attrs.disabled !== false);
const genere = `champ-${useId()}`;
const id = computed(() => String(attrs.id ?? genere));
const idListe = computed(() => `${id.value}-liste`);
const idOption = (i: number): string => `${id.value}-option-${String(i)}`;

const racine = ref<HTMLElement | null>(null);
const champ = ref<HTMLInputElement | null>(null);
const ouvert = ref(false);
/** Texte tapé par l'utilisateur ; `null` : le champ montre le libellé de la valeur choisie. */
const saisie = ref<string | null>(null);
const actif = ref(-1);
// Libellé de la dernière option choisie : il survit à un filtrage serveur qui retire l'option de la liste.
let memo: { valeur: string; libelle: string } | null = null;

const libelleChoisi = computed(() => {
  if (valeur.value === '') return '';
  return props.options.find((o) => o.valeur === valeur.value)?.libelle ?? (memo?.valeur === valeur.value ? memo.libelle : '');
});
const texteAffiche = computed(() => saisie.value ?? libelleChoisi.value);
const groupes = computed(() => grouper(filtrerOptions(props.options, saisie.value ?? '', props.filtrer)));
const plat = computed(() => groupes.value.plat);
const effacerVisible = computed(() => !!props.effacable && !inactif() && (valeur.value !== '' || (saisie.value ?? '') !== ''));
const annonce = computed(() => (!ouvert.value ? '' : props.chargement ? props.libelleRecherche : annonceResultats(plat.value.length, props.vide, props.libelleAnnonce)));
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id.value}-aide`, props.erreur && `${id.value}-erreur`].filter(Boolean).join(' ') || undefined);

// La liste change (filtrage serveur, nouvelles options) : une option active qui n'existe plus ou qui est désactivée est lâchée.
watch(plat, (liste) => {
  if (actif.value >= liste.length || liste[actif.value]?.desactive) actif.value = -1;
});
watch(actif, (i) => {
  if (i >= 0 && ouvert.value) document.getElementById(idOption(i))?.scrollIntoView?.({ block: 'nearest' });
});

function ouvrir(): void {
  if (!inactif()) ouvert.value = true;
}
function fermer(): void {
  ouvert.value = false;
  actif.value = -1;
}
/** Tab, perte du focus, clic hors du composant : ferme sans choisir et rend au champ le libellé de la valeur. */
function abandonner(): void {
  fermer();
  saisie.value = null;
}
function choisir(i: number): void {
  const option = plat.value[i];
  if (!option || option.desactive) return;
  memo = { valeur: option.valeur, libelle: option.libelle };
  saisie.value = null;
  if (valeur.value !== option.valeur) valeur.value = option.valeur;
  fermer();
}
function effacer(): void {
  const avait = (saisie.value ?? '') !== '' || valeur.value !== '';
  memo = null;
  saisie.value = null;
  if (valeur.value !== '') valeur.value = '';
  fermer();
  if (avait) emit('recherche', '');
}
function effacerEtFocaliser(): void {
  effacer();
  champ.value?.focus();
}
function surSaisie(e: Event): void {
  saisie.value = (e.target as HTMLInputElement).value;
  ouvert.value = true;
  actif.value = -1;
  emit('recherche', saisie.value);
}
function surTouche(e: KeyboardEvent): void {
  if (e.altKey || e.ctrlKey || e.metaKey) return;
  switch (e.key) {
    case 'ArrowDown':
    case 'ArrowUp': {
      e.preventDefault();
      const sens = e.key === 'ArrowDown' ? 1 : -1;
      if (ouvert.value) {
        actif.value = optionActive(plat.value, actif.value, sens);
      } else if (!inactif()) {
        ouvert.value = true;
        const choisie = plat.value.findIndex((o) => o.valeur === valeur.value && !o.desactive);
        actif.value = choisie >= 0 ? choisie : optionActive(plat.value, -1, sens);
      }
      break;
    }
    case 'Home':
    case 'End':
      if (!ouvert.value) break;
      e.preventDefault();
      actif.value = e.key === 'Home' ? premiereActive(plat.value) : derniereActive(plat.value);
      break;
    case 'Enter':
      if (!ouvert.value) break;
      e.preventDefault();
      if (actif.value >= 0) choisir(actif.value);
      break;
    case 'Escape':
      if (ouvert.value) {
        e.preventDefault();
        e.stopPropagation();
        fermer();
      } else if ((saisie.value ?? '') !== '' || valeur.value !== '') {
        e.preventDefault();
        e.stopPropagation();
        effacer();
      }
      break;
    case 'Tab':
      abandonner();
      break;
  }
}
function surFocusPerdu(e: FocusEvent): void {
  if (!(e.relatedTarget instanceof Node && racine.value?.contains(e.relatedTarget))) abandonner();
}
function surClicExterieur(e: MouseEvent): void {
  if (e.target instanceof Node && !racine.value?.contains(e.target)) abandonner();
}
watch(ouvert, (o) => {
  if (o) document.addEventListener('mousedown', surClicExterieur);
  else document.removeEventListener('mousedown', surClicExterieur);
});
onBeforeUnmount(() => document.removeEventListener('mousedown', surClicExterieur));
</script>

<template>
  <div class="rk-champ">
    <label :for="id" class="rk-champ-libelle" :class="{ 'rk-sr': libelleMasque }">{{ libelle }} <span v-if="facultatif" class="rk-champ-facultatif">{{ libelleFacultatif }}</span></label>
    <div ref="racine" class="rk-saisie-selection rk-combobox">
      <input
        autocomplete="off"
        v-bind="$attrs"
        :id="id"
        ref="champ"
        type="text"
        role="combobox"
        class="rk-saisie rk-combobox-saisie"
        :class="{ 'rk-saisie-s': taille === 's', 'rk-saisie-effacable': effacerVisible }"
        aria-autocomplete="list"
        :aria-expanded="ouvert"
        :aria-controls="idListe"
        :aria-activedescendant="ouvert && actif >= 0 ? idOption(actif) : undefined"
        :value="texteAffiche"
        :placeholder="indication"
        :disabled="inactif()"
        :aria-describedby="description"
        :aria-invalid="erreur ? true : undefined"
        @input="surSaisie"
        @keydown="surTouche"
        @click="ouvrir"
        @blur="surFocusPerdu"
      />
      <button v-if="effacerVisible" type="button" class="rk-saisie-effacer" :aria-label="libelleEffacer(libelle)" @mousedown.prevent @click="effacerEtFocaliser"><Pictogramme nom="fermer" /></button>
      <div class="rk-combobox-panneau" :hidden="!ouvert" @mousedown.prevent>
        <div :id="idListe" role="listbox" class="rk-combobox-liste" :aria-label="libelle" :aria-busy="chargement || undefined" :hidden="plat.length === 0">
          <div v-for="(g, gi) in groupes.groupes" :key="g.groupe ?? ''" :role="g.groupe === null ? 'presentation' : 'group'" :aria-labelledby="g.groupe === null ? undefined : `${id}-groupe-${String(gi)}`">
            <div v-if="g.groupe !== null" :id="`${id}-groupe-${String(gi)}`" class="menu-rubrique rk-combobox-groupe-titre">{{ g.groupe }}</div>
            <div
              v-for="e in g.entrees"
              :id="idOption(e.index)"
              :key="e.option.valeur"
              role="option"
              class="rk-combobox-option"
              :class="{ 'rk-combobox-option-choisie': e.option.valeur === valeur }"
              :aria-selected="e.index === actif"
              :aria-disabled="e.option.desactive || undefined"
              @click="choisir(e.index)"
            >
              <span class="rk-combobox-option-texte">
                <span class="rk-combobox-option-libelle">{{ e.option.libelle }}</span>
                <span v-if="e.option.description" class="rk-combobox-option-description">{{ e.option.description }}</span>
              </span>
            </div>
          </div>
        </div>
        <p v-if="plat.length === 0" class="rk-combobox-vide">{{ chargement ? libelleRecherche : vide }}</p>
      </div>
      <div class="rk-sr" aria-live="polite" aria-atomic="true">{{ annonce }}</div>
    </div>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
    <p v-if="erreur" :id="`${id}-erreur`" class="rk-champ-erreur">{{ erreur }}</p>
  </div>
</template>
