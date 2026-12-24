<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch, nextTick } from 'vue';
import { bornesEtiquette, geometrie, couleur, textesGraphique, type GraphProps, type Genre } from '../graphiques/svg';
import { classeGraphique, legende, resume, total, valeurJauge } from '../graphiques/presentation';
import { ancreDateFlux, descriptionDate, estVide, indexClavier, placementInfobulle } from '../graphiques/interaction';

const props = defineProps<{ genre: Genre; graphique: GraphProps }>();
const conteneur = ref<HTMLElement>();
const largeur = ref(300);
const actif = ref<number | null>(null);
const dateActive = ref(0);
const identifiant = useId();
const dessin = computed(() => geometrie(props.genre, props.graphique, largeur.value));
const textes = computed(() => textesGraphique(props.graphique.textes));
const legendes = computed(() => legende(props.genre, props.graphique));
const vide = computed(() => estVide(props.graphique));
const infobulle = computed(() => {
  if (actif.value === null) return '';
  return actif.value < dessin.value.formes.length
    ? dessin.value.formes[actif.value]?.texte ?? ''
    : descriptionDate(props.graphique, actif.value - dessin.value.formes.length);
});
const placement = computed(() => {
  if (actif.value === null || !infobulle.value) return undefined;
  const ancre = actif.value < dessin.value.formes.length
    ? dessin.value.formes[actif.value]?.ancre
    : ancreDateFlux(dessin.value, actif.value - dessin.value.formes.length, props.graphique.donnees.length);
  return ancre ? placementInfobulle(ancre, dessin.value.w, dessin.value.h) : undefined;
});
let observateur: ResizeObserver | undefined;
function fermer(event: KeyboardEvent) {
  if (event.key === 'Escape') actif.value = null;
}
function observer() {
  observateur?.disconnect();
  if (!conteneur.value || typeof ResizeObserver === 'undefined') return;
  observateur = new ResizeObserver(entrees => {
    const mesure = entrees[0]?.contentRect.width;
    if (mesure) largeur.value = mesure;
  });
  observateur.observe(conteneur.value);
}
onMounted(() => {
  document.addEventListener('keydown', fermer);
  observer();
});
watch(vide, async () => { await nextTick(); observer(); });
onBeforeUnmount(() => {
  observateur?.disconnect();
  document.removeEventListener('keydown', fermer);
});
function attributs(forme: (typeof dessin.value.formes)[number]) {
  if (forme.degrade === undefined) return forme.attrs;
  return { ...forme.attrs, fill: `url(#${identifiant}-${forme.degrade})` };
}
function annonce(texte: string) {
  return { 'aria-label': texte };
}
function interactions(index: number, texte: string | undefined) {
  if (!texte) return {};
  if (props.genre === 'sparkline') {
    return { mouseenter: () => actif.value = index, mouseleave: () => actif.value = null };
  }
  return {
    mouseenter: () => actif.value = index, mouseleave: () => actif.value = null,
    focus: () => actif.value = index, blur: () => actif.value = null,
  };
}
function parcourir(event: KeyboardEvent, index: number) {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  const prochain = indexClavier(event.key, index, props.graphique.donnees.length);
  dateActive.value = prochain;
  conteneur.value?.querySelector<SVGElement>(`[data-flux-index="${prochain}"]`)?.focus();
}
const styleFigure = computed(() => (
  dessin.value.margeGauche ? { '--rk-graph-marge-y': `${dessin.value.margeGauche}px` } : undefined
));
</script>
<template>
  <figure :class="classeGraphique(genre)" :style="styleFigure">
    <p v-if="vide" role="status">{{ textes.aucuneDonnee }}</p>
    <template v-else>
      <div ref="conteneur" class="rk-graph-dessin">
        <svg :viewBox="`0 0 ${dessin.w} ${dessin.h}`" :height="dessin.h"
          :role="genre === 'sparkline' ? 'img' : 'group'" :aria-label="resume(graphique, genre)">
          <defs>
            <linearGradient v-for="(serie, index) in graphique.series" :id="`${identifiant}-${index}`" :key="serie.cle" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0" :stop-color="couleur(serie, index)" stop-opacity=".32" />
              <stop offset="1" :stop-color="couleur(serie, index)" stop-opacity="0" />
            </linearGradient>
          </defs>
          <component :is="forme.tag" v-for="(forme, index) in dessin.formes" :key="index"
            v-bind="{
              ...attributs(forme),
              ...(forme.texte && genre !== 'sparkline' ? annonce(forme.texte) : {}),
            }"
            :role="forme.texte && genre !== 'sparkline' ? 'img' : undefined"
            :aria-hidden="forme.texte && genre !== 'sparkline' ? undefined : true"
            :tabindex="forme.texte && genre !== 'flux' && genre !== 'sparkline' ? 0 : undefined"
            :class="forme.texte ? 'rk-graph-point' : 'rk-graph-decoration'"
            v-on="interactions(index, forme.texte)" />
          <template v-if="genre === 'flux'">
            <g v-for="(_, index) in graphique.donnees" :key="index" :data-flux-index="index" role="group"
              :tabindex="dateActive % graphique.donnees.length === index ? 0 : -1"
              v-bind="annonce(descriptionDate(graphique, index))"
              @focus="dateActive = index; actif = dessin.formes.length + index" @blur="actif = null" @keydown="parcourir($event, index)">
              <rect :x="index * dessin.w / graphique.donnees.length" y="0" :width="dessin.w / graphique.donnees.length" :height="dessin.h" fill="none" pointer-events="none" />
            </g>
          </template>
        </svg>
        <span v-for="(etiquette, index) in dessin.etiquettes" :key="index" aria-hidden="true" class="rk-graph-etiquette"
          :class="[`rk-graph-etiquette-${etiquette.alignement ?? 'centre'}`, etiquette.classe ? `rk-graph-${etiquette.classe}` : '']"
          :style="{ left: `${etiquette.x / dessin.w * 100}%`, top: `${etiquette.y}px`, ...bornesEtiquette(etiquette) }">
          <i v-if="etiquette.couleur" class="rk-graph-repere" :style="{ '--serie': etiquette.couleur }" />{{ etiquette.texte }}
        </span>
        <div v-if="genre === 'beignet'" class="rk-graph-total" aria-hidden="true"><strong>{{ total(graphique) }}</strong><small>{{ graphique.libelleTotal ?? 'alertes' }}</small></div>
        <div v-if="genre === 'jauge'" class="rk-graph-centre" :aria-hidden="$slots.centre ? undefined : 'true'">
          <slot name="centre">{{ graphique.texteCentre ?? valeurJauge(graphique) }}</slot>
        </div>
        <div v-if="infobulle" class="rk-graph-tip" role="tooltip"
          :data-position="placement?.position" :style="placement?.style">{{ infobulle }}</div>
      </div>
      <ul v-if="legendes.length" class="rk-graph-legende" :aria-label="textes.legende">
        <li v-for="(entree, index) in legendes" :key="index">
          <i class="rk-graph-repere" :style="{ '--serie': entree.couleur }" aria-hidden="true" />
          <span>{{ entree.nom }}</span><span v-if="entree.valeur" class="rk-graph-legende-valeur">{{ entree.valeur }}</span>
        </li>
      </ul>
    </template>
  </figure>
</template>
