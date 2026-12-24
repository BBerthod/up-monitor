<script setup lang="ts">
import { computed } from 'vue';
import LienRadiank from './LienRadiank.vue';
import Pictogramme from './Pictogramme.vue';
import { utiliserLienRadiank } from './lien';
import type { ActionFlottante, EntreeNav } from './types';

/** Quatre onglets au plus, plus « Plus » : cinq entrées de 56 px lisibles à 412 px. Le reste de la navigation s'ouvre depuis `plus`. */
const NB_VISIBLES = 4;

/**
 * Barre d'onglets du mobile (sous 1024 px). `plus` part avec les entrées qui ne tiennent pas dans la barre, pour que l'application ouvre son menu.
 * « Plus » porte `aria-current` quand une de ces entrées est la page courante, ou quand `plusActif` le dit (Réglages, compte).
 */
const props = withDefaults(
  defineProps<{
    actionFlottante?: ActionFlottante | undefined;
    entrees: EntreeNav[];
    libellePlus?: string | undefined;
    libelleNavigation?: string | undefined;
    plusOuvert?: boolean | undefined;
    plusActif?: boolean | undefined;
    /** Identifiant du menu que « Plus » ouvre (`aria-controls`). */
    plusControle?: string | undefined;
  }>(),
  { libellePlus: 'Plus', libelleNavigation: 'Navigation mobile', plusOuvert: false, plusActif: false, plusControle: undefined },
);
defineOptions({ inheritAttrs: false });
defineEmits<{ actionFlottante: [declencheur: HTMLElement]; plus: [reste: EntreeNav[]] }>();

const lien = utiliserLienRadiank();
const visibles = computed(() => props.entrees.slice(0, NB_VISIBLES));
const reste = computed(() => props.entrees.slice(NB_VISIBLES));
const plusCourant = computed(() => props.plusActif || reste.value.some((e) => lien.actif?.(e.href) ?? false));
const nombre = (e: EntreeNav): number => e.badge ?? 0;
</script>

<template>
  <component v-if="actionFlottante?.libelle.trim()" :is="actionFlottante.href !== undefined ? LienRadiank : 'button'"
    v-bind="actionFlottante.href !== undefined ? { href: actionFlottante.href, actif: false } : { type: 'button' }"
    class="rk-fab rk-bouton rk-bouton-sombre" :aria-label="actionFlottante.libelle"
    @click="$emit('actionFlottante', $event.currentTarget as HTMLElement)">
    <span v-if="actionFlottante.icone" class="rk-icone" aria-hidden="true"
      style="display:inline-grid;place-items:center">
      <component :is="actionFlottante.icone" />
    </span>
    <Pictogramme v-else nom="ajouter" />
  </component>
  <nav v-bind="$attrs" :aria-label="libelleNavigation" class="barre-onglets rk-barre">
    <LienRadiank v-for="e in visibles" :key="e.href" :href="e.href" class="onglet">
      <span class="rk-onglet-icone">
        <component :is="e.icone" v-if="e.icone" class="rk-icone" aria-hidden="true" focusable="false" />
        <span v-if="nombre(e) > 0" class="rk-pastille" :class="{ 'rk-critique': e.critique }">
          <template v-if="e.libelleBadge">
            <span aria-hidden="true">{{ e.badge }}</span><span class="rk-sr">{{ e.libelleBadge }}</span>
          </template>
          <template v-else>{{ e.badge }}</template>
        </span>
      </span>
      <span class="rk-libelle">{{ e.libelle }}</span>
    </LienRadiank>
    <button
      type="button"
      class="onglet"
      :aria-current="plusCourant ? 'page' : undefined"
      :aria-expanded="plusOuvert"
      :aria-controls="plusControle"
      @click="$emit('plus', reste)"
    >
      <Pictogramme nom="plus" />
      <span class="rk-libelle">{{ libellePlus }}</span>
    </button>
  </nav>
</template>
