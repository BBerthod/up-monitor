<script setup lang="ts">
import { computed } from 'vue';
import Pictogramme from './Pictogramme.vue';

/**
 * Bandeau d'information en ligne (`div.rk-alerte`) : icône d'état décorative, titre facultatif, message (emplacement par défaut), actions facultatives
 * (emplacement `actions`) et bouton de fermeture facultatif (`fermable`, événement `fermer`). Le composant ne se masque pas lui-même : l'application le retire.
 * Annonce : `assertive` (`role="alert"`) par défaut pour `danger`, `polie` (`role="status"`) pour les autres tons, `aucune` sans rôle.
 */
const props = withDefaults(
  defineProps<{
    ton?: 'info' | 'succes' | 'alerte' | 'danger' | undefined;
    titre?: string | undefined;
    annonce?: 'assertive' | 'polie' | 'aucune' | undefined;
    fermable?: boolean | undefined;
    libelleFermer?: string | undefined;
  }>(),
  { ton: 'info', titre: undefined, annonce: undefined, fermable: false, libelleFermer: 'Fermer' },
);
defineEmits<{ fermer: [] }>();

const role = computed(() => {
  const annonce = props.annonce ?? (props.ton === 'danger' ? 'assertive' : 'polie');
  return annonce === 'assertive' ? 'alert' : annonce === 'polie' ? 'status' : undefined;
});
const icone = computed(() => (props.ton === 'danger' ? 'erreur' : props.ton));
</script>

<template>
  <div class="rk-alerte" :class="`rk-alerte-${ton}`" :role="role">
    <span class="rk-alerte-icone" aria-hidden="true"><Pictogramme :nom="icone" /></span>
    <div class="rk-alerte-corps">
      <p v-if="titre" class="rk-alerte-titre">{{ titre }}</p>
      <div class="rk-alerte-texte"><slot /></div>
      <div v-if="$slots.actions" class="rk-alerte-actions"><slot name="actions" /></div>
    </div>
    <button v-if="fermable" type="button" class="rk-bouton-icone rk-alerte-fermer" :aria-label="libelleFermer" @click="$emit('fermer')"><Pictogramme nom="fermer" /></button>
  </div>
</template>
