<script setup lang="ts">
import { computed, ref, watch } from 'vue';

/** Photo de profil ronde (anneau et pastille « en ligne » viennent de `coque.css`). Sans photo valide, des initiales ou une silhouette stylisée. */
const props = withDefaults(defineProps<{ nom?: string | undefined; initiales?: string | undefined; taille?: number | undefined; src?: string | null | undefined; enLigne?: boolean | undefined; compacte?: boolean | undefined; libelle?: string | undefined }>(), {
  taille: 36,
  src: null,
  enLigne: false,
  compacte: undefined,
  libelle: undefined,
});
const echec = ref(false);
watch(() => props.src, () => { echec.value = false; });
const lettres = computed(() => props.initiales ?? props.nom?.trim().split(/\s+/).slice(0, 2).map(mot => [...mot][0]).join('').toLocaleUpperCase('fr'));
const compacte = computed(() => props.compacte ?? props.taille <= 32);
const style = computed(() => (props.taille === 36 || props.taille === 32 ? undefined : { width: `${props.taille}px`, height: `${props.taille}px` }));
</script>

<template>
  <span class="photo-profil" :class="{ 'photo-profil-compacte': compacte }" :style="style" :data-en-ligne="enLigne ? '' : undefined">
    <img v-if="src && !echec" :src="src" @error="echec = true" :alt="libelle ?? ''" loading="lazy" />
    <span v-else-if="lettres" class="photo-profil-initiales" :role="libelle ? 'img' : undefined" :aria-label="libelle" :aria-hidden="libelle ? undefined : 'true'">{{ lettres }}</span>
    <svg v-else viewBox="0 0 36 36" :role="libelle ? 'img' : undefined" :aria-label="libelle" :aria-hidden="libelle ? undefined : 'true'" focusable="false">
      <rect width="36" height="36" fill="var(--accent-fond)" />
      <circle cx="18" cy="14" r="6" fill="var(--accent)" />
      <path d="M6 36c1-7 6-11 12-11s11 4 12 11z" fill="var(--accent)" />
    </svg>
  </span>
</template>
