<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';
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
  options: OptionFormulaire[];
  name?: string;
}>(), { libelleFacultatif: '(facultatif)' });
const valeur = defineModel<string>({ default: '' });
const id = `radio-${useId()}`;
const attrs = useAttrs();
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id}-aide`, props.erreur && `${id}-erreur`].filter(Boolean).join(' ') || undefined);
</script>
<template>
  <fieldset v-bind="$attrs" class="rk-champ rk-ensemble" :disabled="desactive" :aria-describedby="description" :aria-invalid="erreur ? true : undefined">
    <legend>{{ libelle }} <span v-if="facultatif" class="rk-champ-facultatif">{{ libelleFacultatif }}</span></legend>
    <label v-for="o in options" :key="o.valeur" class="rk-choix"><input v-model="valeur" class="rk-radio" type="radio" :name="name ?? id" :value="o.valeur" :disabled="o.desactive" /><span>{{ o.libelle }}</span></label>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
    <p v-if="erreur" :id="`${id}-erreur`" class="rk-champ-erreur">{{ erreur }}</p>
  </fieldset>
</template>
