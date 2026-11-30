<script setup lang="ts">
import { computed, useId } from 'vue';
import LienRadiank from './LienRadiank.vue';
import type { EntreeNav } from './types';

/**
 * Contenu du panneau « Plus » du mobile (sous 1024 px) : les entrées que `BarreOnglets` ou `CoqueRadiank` émettent (`plus(reste)`), rubriques en titres
 * `.menu-rubrique` et badges comme dans `MenuLateral`. La page courante porte `aria-current`. Le slot par défaut se place sous les liens :
 * le compte de l'application (`BlocCompte` en `tactile`, par exemple). Le DS ne fournit pas le conteneur (feuille, ouverture, focus) : l'application le pose.
 */
const props = withDefaults(
  defineProps<{
    entrees: readonly EntreeNav[];
    /** Nom accessible de la navigation du panneau ; la barre d'onglets garde « Navigation principale ». */
    libelleNavigation?: string | undefined;
    /** Annoncé après un badge critique sans `libelleBadge`. */
    libelleCritique?: string | undefined;
  }>(),
  { libelleNavigation: 'Plus', libelleCritique: 'critique' },
);
const idBase = `panneau-plus-${useId()}`;
// Entrées sans rubrique d'abord, puis les rubriques dans l'ordre où elles apparaissent.
const groupes = computed(() => {
  const titres = [...new Set(props.entrees.flatMap((e) => (e.rubrique ? [e.rubrique] : [])))];
  return [
    { titre: null as string | null, id: `${idBase}-sans`, liens: props.entrees.filter((e) => !e.rubrique) },
    ...titres.map((titre, i) => ({ titre, id: `${idBase}-${String(i)}`, liens: props.entrees.filter((e) => e.rubrique === titre) })),
  ].filter((g) => g.liens.length > 0);
});
</script>

<template>
  <div class="rk-panneau-plus">
    <nav v-if="groupes.length > 0" :aria-label="libelleNavigation">
      <div v-for="g in groupes" :key="g.id" class="menu-groupe">
        <p v-if="g.titre" :id="g.id" class="menu-rubrique rk-menu-groupe-titre">{{ g.titre }}</p>
        <ul class="rk-menu-liste" :aria-labelledby="g.titre ? g.id : undefined">
          <li v-for="e in g.liens" :key="e.href">
            <LienRadiank :href="e.href" class="menu-lien rk-menu-lien">
              <component :is="e.icone" v-if="e.icone" class="rk-icone" aria-hidden="true" focusable="false" />
              <span class="rk-libelle">{{ e.libelle }}</span>
              <span v-if="(e.badge ?? 0) > 0" class="menu-compteur" :class="{ 'rk-critique': e.critique }">
                <template v-if="e.libelleBadge">
                  <span aria-hidden="true">{{ e.badge }}</span><span class="rk-sr">{{ e.libelleBadge }}</span>
                </template>
                <template v-else>
                  {{ e.badge }}<span v-if="e.critique" class="rk-sr">, {{ libelleCritique }}</span>
                </template>
              </span>
            </LienRadiank>
          </li>
        </ul>
      </div>
    </nav>
    <div v-if="$slots.default" class="rk-panneau-plus-pied"><slot /></div>
  </div>
</template>
