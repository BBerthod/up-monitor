<script setup lang="ts">
import { useAttrs, useId } from 'vue';
import LienRadiank from './LienRadiank.vue';
import type { VarianteBouton, TailleBouton } from './types';
defineOptions({ inheritAttrs: false });
const props = withDefaults(defineProps<{ variante?: VarianteBouton; taille?: TailleBouton; type?: 'button' | 'submit' | 'reset'; href?: string; charge?: boolean; desactive?: boolean; bloc?: boolean; presse?: boolean | undefined }>(), { variante: 'secondaire', taille: 'moyen', type: 'button', presse: undefined });
const attrs = useAttrs();
const contenuId = useId();
// `disabled` natif de l'appelant : attribut présent (`''`, `true`), sauf `false`.
const inactif = (): boolean => !!props.desactive || (attrs.disabled !== undefined && attrs.disabled !== null && attrs.disabled !== false);
const emit = defineEmits<{ click: [evenement: MouseEvent] }>();
function bloquer(e: MouseEvent): void {
  if (props.charge || inactif()) { e.preventDefault(); e.stopImmediatePropagation(); }
}
function cliquer(e: MouseEvent): void {
  if (props.charge || inactif()) { e.preventDefault(); e.stopImmediatePropagation(); return; }
  emit('click', e);
}
</script>
<template>
  <component :is="href ? LienRadiank : 'button'" v-bind="$attrs" :href="href" :type="href ? undefined : type" :disabled="href ? undefined : inactif() || charge" :aria-disabled="inactif() || charge || undefined" :aria-busy="charge || undefined" :aria-pressed="presse" :aria-labelledby="$attrs['aria-labelledby'] ?? (charge && !$attrs['aria-label'] ? contenuId : undefined)" :tabindex="href && (inactif() || charge) ? -1 : $attrs.tabindex" class="rk-bouton" :class="[`rk-bouton-${variante}`, `rk-bouton-${taille}`, { 'rk-bouton-bloc': bloc }]" @click.capture="bloquer" @click="cliquer">
    <span :id="contenuId" class="rk-bouton-contenu">
      <span v-if="$slots['icone-avant']" class="rk-icone" aria-hidden="true"><slot name="icone-avant" /></span>
      <slot />
      <span v-if="$slots['icone-apres']" class="rk-icone" aria-hidden="true"><slot name="icone-apres" /></span>
    </span>
  </component>
</template>
