<script lang="ts">
import { TRACES_ISOLIGNES } from '../charte/relief-isolignes-traces';

/** Les niveaux sont pré-générés (`scripts/generer-relief.ts`) et ne dépendent d'aucune prop : partagés par toutes les instances. */
const NIVEAUX = TRACES_ISOLIGNES.map((t, i) => ({ ...t, i }));
const FINS = NIVEAUX.filter((n) => !n.accent);
const ACCENTS = NIVEAUX.filter((n) => n.accent);
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watchEffect } from 'vue';
import { EPAISSEUR_ACCENT, EPAISSEUR_FINE } from '../charte/relief-isolignes';
import { piloterDerive } from '../charte/relief-mode';
import { lancerTrace } from '../charte/relief-trace';

/**
 * Courbes de niveau et particules du fond : isolignes plein cadre, un tracé par niveau défini une fois (`<defs>`) puis rendu par un `<use>`,
 * fin et gris (`.relief-fines`) ou accentué, plus épais, dans la couleur du relief (`.relief-accents`). Intensités par jetons (`relief.css`).
 * `particules` : nombre de points (0 à 20). `amplitude` : multiplicateur de la dérive, 1 = valeur d'Ecryn, 0,5 = plus discret (Up).
 * `mode` : `'trace'` (défaut) dessine les courbes une fois à l'arrivée de la page (une seule fois par chargement : les montages suivants
 * affichent directement le relief fixe) puis plus rien ne bouge ; il n'y a alors pas de particules, et `particules` et `amplitude` sont sans effet.
 * `'calme'` fait dériver 10 s après le montage puis met en pause (`.rk-en-pause`), reprend 10 s au retour du focus de la fenêtre
 * et s'arrête à sa perte ; `'continu'` dérive sans fin (comportement de la 0.7.3) ; `'fixe'` n'anime jamais.
 * `'calme'` et `'continu'` sont déconseillés derrière des cartes en verre (`backdrop-filter`) : la dérive les fait scintiller.
 * L'animation se met aussi en pause quand l'onglet est masqué et disparaît sous `prefers-reduced-motion` (voir `composants.css`).
 */
const props = withDefaults(
  defineProps<{ particules?: number | undefined; amplitude?: number | undefined; mode?: 'trace' | 'calme' | 'continu' | 'fixe' | undefined }>(),
  { particules: 20, amplitude: 1, mode: 'trace' },
);

const POINTS: readonly (readonly [number, number])[] = [
  [120, 160], [310, 720], [460, 320], [610, 880], [720, 160],
  [850, 620], [980, 400], [1120, 840], [1240, 200], [1360, 700],
  [60, 520], [220, 900], [390, 60], [540, 600], [680, 460],
  [790, 940], [920, 80], [1060, 560], [1190, 460], [1400, 940],
];
const uid = useId();
// Aucune prop ne détermine les tracés : le SVG des courbes est rendu une seule fois (`v-once`).
const niveaux = NIVEAUX;
const fins = FINS;
const accents = ACCENTS;
// Un nombre borné inchangé (par exemple 20 puis 99) ne recalcule pas la liste des points.
const nombre = computed(() => Math.max(0, Math.min(POINTS.length, Math.floor(props.particules))));
const points = computed(() => POINTS.slice(0, nombre.value));

const pause = ref(typeof document !== 'undefined' && document.hidden);
const surVisibilite = (): void => {
  pause.value = document.hidden;
};
// Pause du mode calme ou fixe (`.rk-en-pause`) ; elle s'ajoute à celle de l'onglet masqué (`.relief-pause`).
const enPause = ref(props.mode === 'fixe' || props.mode === 'trace');
const racine = ref<HTMLElement | null>(null);
onMounted(() => {
  document.addEventListener('visibilitychange', surVisibilite);
  // Créés dans le hook de montage : les effets sont arrêtés, minuterie, écouteurs et animations retirés, au démontage ou quand `mode` change.
  watchEffect((nettoyer) => nettoyer(piloterDerive(props.mode, (valeur) => { enPause.value = valeur; })));
  watchEffect((nettoyer) => {
    if (props.mode === 'trace') nettoyer(lancerTrace(racine.value?.querySelector('.relief-courbes') ?? null));
  });
});
onBeforeUnmount(() => document.removeEventListener('visibilitychange', surVisibilite));
</script>

<template>
  <div ref="racine" aria-hidden="true" data-relief class="relief-topo rk-relief" :class="{ 'relief-mode-trace': mode === 'trace', 'relief-pause': pause, 'rk-en-pause': enPause }" :style="{ '--relief-amplitude': amplitude }">
    <svg v-once class="relief-ondulation relief-courbes" viewBox="0 0 1440 1000" preserveAspectRatio="none" focusable="false">
      <g class="relief-lignes" fill="none" stroke-linejoin="round" stroke-linecap="round">
        <defs>
          <linearGradient :id="`relief-${uid}-accent`" gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="1440" y2="1000">
            <stop offset="0" class="relief-accent-plein" />
            <stop offset="0.35" class="relief-accent-sombre" />
            <stop offset="0.65" class="relief-accent-plein" />
            <stop offset="1" class="relief-accent-sombre" />
          </linearGradient>
          <path v-for="n in niveaux" :id="`relief-${uid}-${n.i}`" :key="n.i" :d="n.d" vector-effect="non-scaling-stroke" />
        </defs>
        <g class="relief-fines" stroke="var(--relief-trait-fin)" :stroke-width="EPAISSEUR_FINE">
          <use v-for="n in fins" :key="n.i" :href="`#relief-${uid}-${n.i}`" class="relief-niveau" />
        </g>
        <g class="relief-accents" :stroke="`url(#relief-${uid}-accent)`" :stroke-width="EPAISSEUR_ACCENT">
          <use v-for="n in accents" :key="n.i" :href="`#relief-${uid}-${n.i}`" class="relief-niveau relief-niveau-accent" />
        </g>
      </g>
    </svg>
    <svg v-if="mode !== 'trace'" v-memo="[points]" class="relief-ondulation relief-couche-particules" viewBox="0 0 1440 1000" preserveAspectRatio="none" focusable="false">
      <g class="relief-particules" fill="var(--trait-relief)">
        <circle
          v-for="(p, i) in points"
          :key="i"
          class="relief-particule"
          :cx="p[0]"
          :cy="p[1]"
          r="2.6"
          :style="{ animationDuration: `${14 + (i % 5) * 2}s`, animationDelay: `${-i * 3.1}s` }"
        />
      </g>
    </svg>
  </div>
</template>
