<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';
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
  type?: string;
  multiligne?: boolean;
  prefixe?: string;
  suffixe?: string;
}>(), { taille: 'm', libelleFacultatif: '(facultatif)' });
const valeur = defineModel<string>({ default: '' });
const attrs = useAttrs();
// `disabled` natif de l'appelant : attribut présent (`''`, `true`), sauf `false`.
const inactif = (): boolean => !!props.desactive || (attrs.disabled !== undefined && attrs.disabled !== null && attrs.disabled !== false);
const genere = `champ-${useId()}`;
const id = computed(() => String(attrs.id ?? genere));
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id.value}-aide`, props.erreur && `${id.value}-erreur`].filter(Boolean).join(' ') || undefined);
</script>
<template>
  <div class="rk-champ">
    <label :for="id" class="rk-champ-libelle">{{ libelle }} <span v-if="facultatif" class="rk-champ-facultatif">{{ libelleFacultatif }}</span></label>
    <div class="rk-saisie-groupe">
      <span v-if="prefixe" class="rk-saisie-prefixe">{{ prefixe }}</span>
      <component :is="multiligne ? 'textarea' : 'input'" v-bind="$attrs" :id="id" :type="multiligne ? undefined : type" :value="valeur" class="rk-saisie" :class="{ 'rk-saisie-s': taille === 's' }" :disabled="inactif()" :aria-describedby="description" :aria-invalid="erreur ? true : undefined" @input="valeur = ($event.target as HTMLInputElement).value" />
      <span v-if="suffixe" class="rk-saisie-suffixe">{{ suffixe }}</span>
    </div>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
    <p v-if="erreur" :id="`${id}-erreur`" class="rk-champ-erreur">{{ erreur }}</p>
  </div>
</template>
