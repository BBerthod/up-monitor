<script setup lang="ts">
import type { EChartsOption } from 'echarts';
import { onBeforeUnmount, onMounted, useId, useTemplateRef, watch } from 'vue';
import { piloterGraphique, STYLE_MASQUE, styleDessin, type ElementGraphique, type FabriqueGraphique, type MiseAJourGraphique, type PiloteGraphique } from '../graphiques/enveloppe';

/**
 * Enveloppe ECharts. `option` : option déjà construite par une fabrique de `src/graphiques`. `fabrique` : fonction
 * `({ largeur, sombre }) => option`, rappelée avec la largeur mesurée du conteneur et à chaque changement de thème.
 * Sans `fabrique`, un changement de thème recrée l'instance avec le thème ECharts du mode mais ne reconstruit pas `option`.
 * ECharts se charge à la demande ; l'instance n'est créée qu'une fois le conteneur mesuré avec une largeur non nulle.
 * `miseAJour` : `'remplacer'` (défaut) ou liste des composants remplacés lors d'une fusion (`replaceMerge`).
 * `hauteur` : pixels si nombre, longueur CSS si chaîne. Événements : `element` (clic sur un élément de série) et
 * `categorie` (clic dans la grille d'un axe de catégories, index de la catégorie).
 * Le dessin est un `role="img"` nommé par `libelle`, décrit par `description`.
 */
const props = withDefaults(
  defineProps<{
    option?: EChartsOption | undefined;
    fabrique?: FabriqueGraphique | undefined;
    hauteur?: number | string | undefined;
    libelle: string;
    description?: string | undefined;
    chargement?: boolean | undefined;
    miseAJour?: MiseAJourGraphique | undefined;
  }>(),
  { hauteur: 280, chargement: false, miseAJour: 'remplacer' },
);

const emit = defineEmits<{ element: [element: ElementGraphique]; categorie: [index: number] }>();

const cible = useTemplateRef<HTMLDivElement>('cible');
const idDescription = `graph-${useId()}`;
let pilote: PiloteGraphique | null = null;

onMounted(() => {
  const el = cible.value;
  if (el === null) return;
  pilote = piloterGraphique(el, {
    option: () => props.option,
    fabrique: () => props.fabrique,
    chargement: () => props.chargement,
    miseAJour: () => props.miseAJour,
    surElement: (element) => emit('element', element),
    surCategorie: (index) => emit('categorie', index),
  });
});

onBeforeUnmount(() => {
  pilote?.liberer();
  pilote = null;
});

watch(() => props.option, () => {
  if (!props.fabrique) pilote?.afficher();
});
watch(() => props.fabrique, () => pilote?.afficher());
watch(() => props.chargement, () => pilote?.signalerChargement());
watch(() => props.hauteur, () => pilote?.redimensionner(), { flush: 'post' });
</script>

<template>
  <div class="rk-graph" role="img" :aria-label="libelle" :aria-describedby="description !== undefined ? idDescription : undefined" :aria-busy="chargement" data-graphique>
    <div ref="cible" aria-hidden="true" :style="styleDessin(hauteur)" />
    <span v-if="description !== undefined" :id="idDescription" :style="STYLE_MASQUE">{{ description }}</span>
  </div>
</template>
