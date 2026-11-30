<script setup lang="ts">
import { computed, ref, useAttrs, useId } from 'vue';
import Pictogramme from './Pictogramme.vue';
import type { OptionFormulaire } from './types';
defineOptions({ inheritAttrs: false });
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript. Reprend `ChampProps` (./types), vérifié par tests/vue/props-locales.test.ts.
const props = withDefaults(defineProps<{
  libelle: string;
  aide?: string | undefined;
  erreur?: string | undefined;
  facultatif?: boolean | undefined;
  /** Texte du repère `facultatif`. */
  libelleFacultatif?: string | undefined;
  desactive?: boolean | undefined;
  taille?: 's' | 'm' | undefined;
  options: OptionFormulaire[];
  /** Première option vide, désactivée et masquée, choisie tant que la valeur est vide. */
  indication?: string | undefined;
  /** Bouton « Effacer » : visible quand une valeur est choisie, il remet la valeur à la chaîne vide. */
  effacable?: boolean | undefined;
  /** Nom accessible du bouton « Effacer », construit depuis le libellé du champ. */
  libelleEffacer?: ((libelle: string) => string) | undefined;
}>(), { taille: 'm', libelleFacultatif: '(facultatif)', libelleEffacer: (l: string) => `Effacer ${l}` });
const valeur = defineModel<string>({ default: '' });
const attrs = useAttrs();
// `disabled` natif de l'appelant : attribut présent (`''`, `true`), sauf `false`.
const inactif = (): boolean => !!props.desactive || (attrs.disabled !== undefined && attrs.disabled !== null && attrs.disabled !== false);
const genere = `champ-${useId()}`;
const id = computed(() => String(attrs.id ?? genere));
const select = ref<HTMLSelectElement | null>(null);
const effacerVisible = computed(() => !!props.effacable && valeur.value !== '' && !inactif());
function effacer(): void {
  valeur.value = '';
  select.value?.focus();
}
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id.value}-aide`, props.erreur && `${id.value}-erreur`].filter(Boolean).join(' ') || undefined);
</script>
<template>
  <div class="rk-champ">
    <label :for="id" class="rk-champ-libelle">{{ libelle }} <span v-if="facultatif" class="rk-champ-facultatif">{{ libelleFacultatif }}</span></label>
    <div class="rk-saisie-selection">
      <select v-bind="$attrs" :id="id" ref="select" v-model="valeur" class="rk-saisie" :class="{ 'rk-saisie-s': taille === 's', 'rk-saisie-effacable': effacable }" :disabled="inactif()" :aria-describedby="description" :aria-invalid="erreur ? true : undefined">
        <option v-if="indication" value="" disabled hidden>{{ indication }}</option>
        <option v-for="o in options" :key="o.valeur" :value="o.valeur" :disabled="o.desactive">{{ o.libelle }}</option>
      </select>
      <button v-if="effacerVisible" type="button" class="rk-saisie-effacer" :aria-label="libelleEffacer(libelle)" @click="effacer"><Pictogramme nom="fermer" /></button>
    </div>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
    <p v-if="erreur" :id="`${id}-erreur`" class="rk-champ-erreur">{{ erreur }}</p>
  </div>
</template>
