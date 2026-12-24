<script setup lang="ts">
import { computed, inject, useId } from 'vue';
import Pictogramme from './Pictogramme.vue';
import { CLE_DANS_VUE_MENU, utiliserMenuActions } from './menu-actions';

/**
 * Entrée d'un `MenuActions`. `coche` défini : l'entrée est un `menuitemradio` (`aria-checked`) et affiche une coche quand il est vrai ;
 * avec `typeCoche="case"`, c'est un `menuitemcheckbox`, qui garde le menu ouvert par défaut. `garderOuvert` : la sélection ne ferme pas le menu (bascules successives).
 * `desactive` : l'entrée reste atteignable au clavier mais ne se sélectionne pas ; `raison` s'affiche alors dessous, reliée par `aria-describedby`.
 * `ouvre` : identifiant d'une `VueMenu` que l'entrée ouvre au lieu de sélectionner. Une sélection émet `selection`, puis le menu se ferme.
 */
const props = withDefaults(
  defineProps<{
    libelle: string;
    /** Ligne secondaire sous le libellé. */
    description?: string | undefined;
    desactive?: boolean | undefined;
    raison?: string | undefined;
    danger?: boolean | undefined;
    coche?: boolean | undefined;
    /** `radio` (défaut) : un choix parmi d'autres ; `case` : une case à cocher. Sans effet sans `coche`. */
    typeCoche?: 'radio' | 'case' | undefined;
    /** La sélection ne ferme pas le menu. Par défaut vrai pour une case, faux sinon. */
    garderOuvert?: boolean | undefined;
    /** Faux : la sélection ferme le menu sans rendre le focus à l'ancre (l'action retire l'ancre du document). Sans effet avec `ouvre` ou `garderOuvert`. */
    rendreFocus?: boolean | undefined;
    /** Valeur courante, affichée à droite du libellé (texte court) ; elle fait partie du nom accessible. Avec `ouvre`, le chevron la suit. */
    valeur?: string | undefined;
    ouvre?: string | undefined;
  }>(),
  { description: undefined, desactive: false, raison: undefined, danger: false, coche: undefined, typeCoche: 'radio', garderOuvert: undefined, rendreFocus: true, valeur: undefined, ouvre: undefined },
);
const emit = defineEmits<{ selection: [] }>();
const menu = utiliserMenuActions();
const dansVue = inject(CLE_DANS_VUE_MENU, false);
const visible = computed(() => menu.vue.value === null || dansVue);
const id = `entree-menu-${useId()}`;
const idDescription = `${id}-description`;
const idRaison = `${id}-raison`;
const raisonAffichee = computed(() => (props.desactive && props.raison ? props.raison : undefined));
const decrit = computed(() => [props.description ? idDescription : undefined, raisonAffichee.value ? idRaison : undefined].filter(Boolean).join(' ') || undefined);

function choisir(): void {
  if (props.desactive) return;
  if (props.ouvre !== undefined) {
    menu.ouvrirVue(props.ouvre);
    return;
  }
  emit('selection');
  if (!(props.garderOuvert ?? (props.coche !== undefined && props.typeCoche === 'case'))) menu.fermer(props.rendreFocus);
}
</script>

<template>
  <button
    v-if="visible"
    type="button"
    :role="coche === undefined ? 'menuitem' : typeCoche === 'case' ? 'menuitemcheckbox' : 'menuitemradio'"
    :aria-checked="coche"
    :aria-disabled="desactive || undefined"
    :aria-describedby="decrit"
    :tabindex="-1"
    :data-ouvre="ouvre"
    class="rk-menu-actions-entree"
    :class="{ 'rk-menu-actions-danger': danger }"
    @click="choisir"
  >
    <span v-if="coche !== undefined" class="rk-menu-actions-coche" aria-hidden="true">
      <svg v-if="coche" class="rk-icone" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M20 6 9 17l-5-5" /></svg>
    </span>
    <span class="rk-menu-actions-texte">
      <span class="rk-menu-actions-libelle">{{ libelle }}</span>
      <span v-if="description" :id="idDescription" class="rk-menu-actions-detail">{{ description }}</span>
      <span v-if="raisonAffichee" :id="idRaison" class="rk-menu-actions-detail">{{ raisonAffichee }}</span>
    </span>
    <span v-if="valeur" class="rk-menu-actions-valeur">{{ valeur }}</span>
    <span v-if="ouvre !== undefined" class="rk-menu-actions-suite" aria-hidden="true"><Pictogramme nom="chevron" /></span>
  </button>
</template>
