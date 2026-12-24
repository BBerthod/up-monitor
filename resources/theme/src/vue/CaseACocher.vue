<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';
defineOptions({ inheritAttrs: false });
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript. Reprend `Omit<ChampProps, 'erreur' | 'facultatif' | 'libelleFacultatif'>` (./types), vérifié par tests/vue/props-locales.test.ts.
const props = defineProps<{
  libelle: string;
  aide?: string | undefined;
  desactive?: boolean | undefined;
  indetermine?: boolean;
}>();
const valeur = defineModel<boolean>({ default: false });
const attrs = useAttrs();
const genere = `choix-${useId()}`;
const id = computed(() => String(attrs.id ?? genere));
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id.value}-aide`].filter(Boolean).join(' ') || undefined);
</script>
<template>
  <div class="rk-champ">
    <label class="rk-choix" :for="id"><input v-bind="$attrs" :id="id" v-model="valeur" type="checkbox" :indeterminate="indetermine" class="rk-case" :disabled="desactive" :aria-describedby="description" /><span>{{ libelle }}</span></label>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
  </div>
</template>
