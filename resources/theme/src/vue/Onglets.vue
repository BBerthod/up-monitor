<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { navigationItinerante } from '../charte/clavier';
import { suivreDebord, type SuiviDebord } from '../charte/debord-onglets';
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript. Reprend `OngletsProps` (./types), vérifié par tests/vue/props-locales.test.ts.
const props = withDefaults(
  defineProps<{
    onglets: readonly { id: string; libelle: string; compte?: number | string | undefined; desactive?: boolean | undefined }[];
    /** Nom accessible de la liste d'onglets (`aria-label`). */
    libelle: string;
    /** À `false`, seule la liste est rendue : le contenu est routé ailleurs. */
    panneau?: boolean | undefined;
  }>(),
  { panneau: true },
);
defineSlots<{ default?: (props: { id: string }) => unknown }>();
const valeur = defineModel<string>();

const base = `onglets-${useId()}`;
const idOnglet = (id: string): string => `${base}-onglet-${id}`;
const idPanneau = `${base}-panneau`;
const liste = ref<HTMLElement | null>(null);

/** L'onglet sélectionné : absent si la valeur ne désigne aucun onglet. */
const courant = computed(() => props.onglets.find((o) => o.id === valeur.value)?.id);
/** Tabulation itinérante : l'actif, à défaut le premier onglet utilisable, pour que la liste reste atteignable. */
const focalisable = computed(() => courant.value ?? props.onglets.find((o) => !o.desactive)?.id);

function choisir(id: string): void {
  if (valeur.value !== id) valeur.value = id;
}

/** Motif APG, activation automatique : le focus suit et la sélection change, en sautant les onglets désactivés. */
function clavier(e: KeyboardEvent): void {
  if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
  const boutons = Array.from(liste.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]') ?? []);
  const depart = boutons.indexOf((e.target as HTMLElement).closest<HTMLButtonElement>('[role="tab"]') as HTMLButtonElement);
  const n = props.onglets.length;
  if (depart < 0 || n !== boutons.length) return;
  if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(e.key)) return;
  e.preventDefault();
  const cible = navigationItinerante({ touche: e.key, indice: depart, nombre: n, orientation: 'horizontale', desactives: (j) => props.onglets[j]?.desactive === true });
  if (cible === null) return;
  boutons[cible]?.focus();
  choisir(props.onglets[cible]!.id);
}

/** Ramène l'onglet actif au centre de la liste, sans faire défiler la page. Pas d'animation si le mouvement est réduit. */
function montrerActif(): void {
  const barre = liste.value;
  const actif = barre?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]');
  if (!barre || !actif || typeof barre.scrollTo !== 'function') return;
  const b = barre.getBoundingClientRect();
  const a = actif.getBoundingClientRect();
  const reduit = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  barre.scrollTo({ left: barre.scrollLeft + a.left - b.left - (b.width - a.width) / 2, behavior: reduit ? 'auto' : 'smooth' });
}
/** Indice de débordement : `data-debord-debut` / `data-debord-fin` sur la liste, pour le fondu de bord du CSS. */
let debord: SuiviDebord | undefined;
onMounted(() => {
  if (liste.value) debord = suivreDebord(liste.value);
  montrerActif();
});
onBeforeUnmount(() => debord?.arreter());
watch(courant, () => void nextTick(montrerActif));
watch(() => props.onglets.map((o) => `${o.libelle}\u0000${o.compte ?? ''}`).join('\u0001'), () => debord?.mesurer(), { flush: 'post' });
</script>
<template>
  <div class="rk-onglets">
    <div ref="liste" role="tablist" class="rk-onglets-liste verre" :aria-label="libelle" @keydown="clavier">
      <button
        v-for="o in onglets"
        :id="idOnglet(o.id)"
        :key="o.id"
        type="button"
        role="tab"
        class="rk-onglet"
        :aria-selected="o.id === courant"
        :aria-controls="panneau && o.id === courant ? idPanneau : undefined"
        :tabindex="o.id === focalisable ? 0 : -1"
        :disabled="o.desactive"
        @click="choisir(o.id)"
      >
        {{ o.libelle }}<span v-if="o.compte !== undefined" class="rk-onglet-compte">{{ o.compte }}</span>
      </button>
    </div>
    <div v-if="panneau && courant !== undefined" :id="idPanneau" role="tabpanel" class="rk-onglets-panneau" :aria-labelledby="idOnglet(courant)" tabindex="0">
      <slot :id="courant" />
    </div>
  </div>
</template>
