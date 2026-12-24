<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, useTemplateRef, watch } from 'vue';
import { annonceResultats, derniereActive, filtrerCommandes, grouper, optionActive, premiereActive } from '../charte/combobox';
import { creerRecherchePalette, type EtatRecherchePalette } from '../charte/recherche-palette';
import { utiliserDialogueNatif } from './dialogue-natif';
import Icone from './Icone.vue';
import Pictogramme from './Pictogramme.vue';
import type { CommandePalette } from './types';

/**
 * Palette de commandes : dialogue modal (élément natif `<dialog>`, comme `Modale`) avec un champ de recherche et la liste des commandes,
 * groupées. Même motif ARIA et mêmes touches que `Combobox` (↓ ↑ Début Fin, Entrée), la liste étant toujours ouverte : la première commande
 * libre est active à l'ouverture et après chaque frappe. Entrée exécute la commande active puis ferme (sauf `garderOuvert`) ; Échap vide la recherche, puis ferme.
 * Le focus revient à l'élément qui l'avait à l'ouverture. `ouvert` est contrôlé (`v-model:ouvert`) ; `useRaccourciPalette()` l'ouvre sur ⌘K ou Ctrl+K.
 * Avec `rechercher`, les résultats asynchrones suivent les commandes filtrées ; le texte du champ se lie par `v-model:recherche`.
 */
const props = withDefaults(
  defineProps<{
    commandes: CommandePalette[];
    /** Nom accessible du dialogue et de la liste. */
    libelle?: string | undefined;
    /** Texte du champ vide, aussi son nom accessible. */
    indication?: string | undefined;
    /** Texte quand aucune commande ne correspond. */
    vide?: string | undefined;
    /** Annonce du nombre de résultats (`aria-live`), quand il y en a au moins un. */
    libelleAnnonce?: ((nombre: number) => string) | undefined;
    /**
     * Recherche asynchrone (serveur ou index local) : appelée après `delaiRecherche` ms quand le texte, sans espaces de bord, atteint `longueurMin`.
     * Ses résultats suivent les commandes filtrées, sans filtrage local, groupés par leur `groupe`. `signal` est annulé quand la requête devient périmée.
     */
    rechercher?: ((texte: string, signal: AbortSignal) => Promise<CommandePalette[]>) | undefined;
    /** Attente en millisecondes entre la dernière frappe et la recherche. */
    delaiRecherche?: number | undefined;
    /** Longueur minimale du texte pour lancer la recherche. */
    longueurMin?: number | undefined;
    /** Ligne d'état pendant la recherche. */
    libelleChargement?: string | undefined;
    /** Ligne d'état quand la recherche échoue. */
    libelleErreur?: string | undefined;
  }>(),
  {
    libelle: 'Palette de commandes', indication: 'Rechercher une commande', vide: 'Aucune commande', libelleAnnonce: undefined,
    rechercher: undefined, delaiRecherche: 200, longueurMin: 1, libelleChargement: 'Recherche…', libelleErreur: 'Recherche impossible. Réessayez.',
  },
);
const ouvert = defineModel<boolean>('ouvert', { default: false });
/** Texte du champ (`v-model:recherche`), vidé à chaque ouverture. */
const texte = defineModel<string>('recherche', { default: '' });

const dialogue = useTemplateRef<HTMLDialogElement>('dialogue');
const { surFermeture, surAnnulation, surEchap, surAppui, surClic } = utiliserDialogueNatif({
  ouvert,
  dialogue,
  fermable: () => true,
  avantFermeture: () => undefined,
});
const id = `palette-${useId()}`;
const idListe = `${id}-liste`;
const idOption = (i: number): string => `${id}-option-${String(i)}`;
const champ = ref<HTMLInputElement | null>(null);
const actif = ref(-1);
const AUCUN: CommandePalette[] = [];

const etatRecherche = shallowRef<EtatRecherchePalette<CommandePalette>>({ etat: 'inactif' });
const controleur = creerRecherchePalette<CommandePalette>({
  rechercher: (t, signal) => (props.rechercher ? props.rechercher(t, signal) : Promise.resolve([])),
  get delai() { return props.delaiRecherche; },
  get longueurMin() { return props.longueurMin; },
  surEtat: (e) => { etatRecherche.value = e; },
});
const resultats = computed(() => (etatRecherche.value.etat === 'succes' ? etatRecherche.value.resultats : AUCUN));
const chargement = computed(() => etatRecherche.value.etat === 'chargement');
const statut = computed(() => (chargement.value ? props.libelleChargement : etatRecherche.value.etat === 'erreur' ? props.libelleErreur : ''));

const groupes = computed(() => grouper([...filtrerCommandes(props.commandes, texte.value), ...resultats.value]));
const plat = computed(() => groupes.value.plat);
// Pendant la recherche, une seule annonce (le libellé de chargement), puis le total ; en erreur, le libellé d'erreur.
const annonce = computed(() => (ouvert.value ? statut.value || annonceResultats(plat.value.length, props.vide, props.libelleAnnonce) : ''));

// La première commande libre est active : après chaque frappe, et quand la liste change. Quand seuls les résultats changent (même texte),
// l'option active reste la même commande (par `id`) si elle est encore là.
watch([plat, texte, resultats], ([liste, t, r], avant) => {
  if (avant && avant[1] === t && avant[2] !== r) {
    const id = avant[0]?.[actif.value]?.id;
    const garde = id === undefined ? -1 : liste.findIndex((c) => c.id === id && !c.desactive);
    actif.value = garde >= 0 ? garde : premiereActive(liste);
    return;
  }
  actif.value = premiereActive(liste);
}, { immediate: true });
// La recherche suit le texte, palette ouverte ; la fermeture et le démontage l'arrêtent (minuteur effacé, requête annulée).
watch([texte, () => props.rechercher !== undefined], ([t, avecRecherche]) => {
  if (!ouvert.value) return;
  if (avecRecherche) controleur.lancer(t);
  else controleur.arreter();
}, { immediate: true });
onBeforeUnmount(() => controleur.arreter());
watch(actif, (i) => {
  if (i >= 0 && ouvert.value) document.getElementById(idOption(i))?.scrollIntoView?.({ block: 'nearest' });
});
// À l'ouverture : recherche vide, première commande active, focus dans le champ (le dialogue s'ouvre avant, son observateur est déclaré le premier).
watch(ouvert, (o) => {
  if (!o) {
    controleur.arreter();
    return;
  }
  texte.value = '';
  actif.value = premiereActive(plat.value);
  void nextTick(() => champ.value?.focus());
}, { flush: 'post' });

function executer(i: number): void {
  const commande = plat.value[i];
  if (!commande || commande.desactive) return;
  commande.surExecution();
  if (commande.garderOuvert) {
    champ.value?.focus();
    return;
  }
  ouvert.value = false;
}
function surSaisie(e: Event): void {
  texte.value = (e.target as HTMLInputElement).value;
}
function surTouche(e: KeyboardEvent): void {
  if (e.altKey || e.ctrlKey || e.metaKey) return;
  switch (e.key) {
    case 'ArrowDown':
      e.preventDefault();
      actif.value = optionActive(plat.value, actif.value, 1);
      break;
    case 'ArrowUp':
      e.preventDefault();
      actif.value = optionActive(plat.value, actif.value, -1);
      break;
    case 'Home':
      e.preventDefault();
      actif.value = premiereActive(plat.value);
      break;
    case 'End':
      e.preventDefault();
      actif.value = derniereActive(plat.value);
      break;
    case 'Enter':
      e.preventDefault();
      executer(actif.value);
      break;
    case 'Escape':
      // Une recherche en cours se vide d'abord ; sinon l'Échap est laissé au dialogue, qui ferme.
      if (texte.value !== '') {
        e.preventDefault();
        texte.value = '';
      }
      break;
  }
}
</script>

<template>
  <dialog
    ref="dialogue"
    class="rk-modale rk-palette"
    :aria-label="libelle"
    @cancel="surAnnulation"
    @close="surFermeture"
    @keydown.esc="surEchap"
    @mousedown="surAppui"
    @click="surClic"
  >
    <div class="rk-palette-entete">
      <Pictogramme nom="recherche" />
      <input
        ref="champ"
        type="text"
        role="combobox"
        class="rk-palette-saisie"
        autocomplete="off"
        aria-autocomplete="list"
        aria-expanded="true"
        :aria-controls="idListe"
        :aria-activedescendant="actif >= 0 ? idOption(actif) : undefined"
        :aria-label="indication"
        :placeholder="indication"
        :value="texte"
        @input="surSaisie"
        @keydown="surTouche"
      />
    </div>
    <div class="rk-palette-liste" @mousedown.prevent>
      <div :id="idListe" role="listbox" class="rk-combobox-liste" :aria-label="libelle" :aria-busy="chargement || undefined" :hidden="plat.length === 0">
        <div v-for="(g, gi) in groupes.groupes" :key="g.groupe ?? ''" :role="g.groupe === null ? 'presentation' : 'group'" :aria-labelledby="g.groupe === null ? undefined : `${id}-groupe-${String(gi)}`">
          <div v-if="g.groupe !== null" :id="`${id}-groupe-${String(gi)}`" class="menu-rubrique rk-combobox-groupe-titre">{{ g.groupe }}</div>
          <div
            v-for="e in g.entrees"
            :id="idOption(e.index)"
            :key="e.option.id"
            role="option"
            class="rk-combobox-option"
            :aria-selected="e.index === actif"
            :aria-disabled="e.option.desactive || undefined"
            @click="executer(e.index)"
          >
            <Icone v-if="e.option.icone" :nom="e.option.icone" taille="sm" class="rk-palette-icone" />
            <span class="rk-combobox-option-texte">
              <span class="rk-combobox-option-libelle">{{ e.option.libelle }}</span>
              <span v-if="e.option.description" class="rk-combobox-option-description">{{ e.option.description }}</span>
            </span>
            <span v-if="e.option.raccourci?.length" class="rk-palette-raccourci"><kbd v-for="(touche, ti) in e.option.raccourci" :key="ti">{{ touche }}</kbd></span>
          </div>
        </div>
      </div>
      <p v-if="plat.length === 0 && !chargement" class="rk-combobox-vide">{{ vide }}</p>
      <p v-if="statut" class="rk-palette-statut">{{ statut }}</p>
    </div>
    <div class="rk-sr" aria-live="polite" aria-atomic="true">{{ annonce }}</div>
  </dialog>
</template>
