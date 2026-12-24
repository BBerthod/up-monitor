<script setup lang="ts">
import { computed, h, type FunctionalComponent } from 'vue';
import Infobulle from './Infobulle.vue';

/**
 * Action du volet : bouton pleine largeur aligné à gauche. Le slot `icone` place un pictogramme devant le libellé ; le clic émet `click`.
 * `desactive` : l'action reste atteignable au clavier (`aria-disabled`) mais n'émet jamais `click`. `raison` (seulement si `desactive`)
 * s'affiche sous le libellé et en infobulle, reliée à l'action par `aria-describedby`.
 */
const props = withDefaults(
  defineProps<{
    libelle: string;
    desactive?: boolean | undefined;
    raison?: string | undefined;
    danger?: boolean | undefined;
  }>(),
  { desactive: false, raison: undefined, danger: false },
);
const emit = defineEmits<{ click: [] }>();
const raisonAffichee = computed(() => (props.desactive && props.raison ? props.raison : undefined));

// Enveloppe le bouton dans une infobulle seulement quand il y a une raison à dire.
const Enveloppe: FunctionalComponent = (_props, { slots }) => (raisonAffichee.value ? h(Infobulle, { texte: raisonAffichee.value }, slots.default) : slots.default?.());

function cliquer(): void {
  if (!props.desactive) emit('click');
}
</script>

<template>
  <Enveloppe>
    <button type="button" :aria-disabled="desactive || undefined" class="rk-bouton rk-bouton-discret rk-bouton-moyen rk-bouton-bloc rk-volet-action" :class="{ 'rk-volet-action-danger': danger }" @click="cliquer">
      <span v-if="$slots.icone" class="rk-icone" aria-hidden="true"><slot name="icone" /></span>
      <span class="rk-volet-action-texte">
        <span class="rk-volet-action-libelle">{{ libelle }}</span>
        <!-- Visible pour le toucher, qui n'a pas d'infobulle ; l'infobulle porte la version lue par les lecteurs d'écran. -->
        <span v-if="raisonAffichee" class="rk-volet-action-raison" aria-hidden="true">{{ raisonAffichee }}</span>
      </span>
    </button>
  </Enveloppe>
</template>
