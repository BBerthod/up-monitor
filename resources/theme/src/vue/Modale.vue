<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { suivreVoletOuvert } from '../charte/volet-modale';
import { utiliserDialogueNatif } from './dialogue-natif';
import Pictogramme from './Pictogramme.vue';
import type { OrigineFermetureModale, TailleModale } from './types';

/**
 * Modale sur l'élément natif `<dialog>` ouvert par `showModal()` : piège de focus, Échap et couche supérieure viennent du navigateur.
 * `ouvert` est contrôlé (`v-model:ouvert`). `fermable` (vrai par défaut) : le bouton, Échap et le clic sur le voile ferment ; faux : seul le code ferme.
 * `avantFermeture(origine)` est consultée à chaque demande de fermeture de l'utilisateur ; `false` la refuse (rien n'est émis). Une fermeture par le code ne la consulte pas.
 * Le focus revient à l'élément qui avait le focus à l'ouverture. Slots : `titre` et `surtitre` (prioritaires sur les props), `resume-volet` (résumé du bloc repliable), défaut (corps), `entete-actions` (entre le titre et le bouton de fermeture), `pied` (actions)
 * et `volet` (actions et propriétés : colonne à droite du corps à partir de 768 px, bloc repliable `libelleVolet` sous 768 px ; sans ce slot, la modale ne change pas).
 */
const props = withDefaults(
  defineProps<{
    titre: string;
    surtitre?: string | undefined;
    description?: string | undefined;
    /** Fond plein par défaut, verre fort sur demande. */
    matiere?: 'pleine' | 'verre' | undefined;
    taille?: TailleModale | undefined;
    fermable?: boolean | undefined;
    libelleFermer?: string | undefined;
    avantFermeture?: ((origine: OrigineFermetureModale) => boolean) | undefined;
    /** Libellé du bloc repliable du volet sous 768 px. */
    libelleVolet?: string | undefined;
  }>(),
  { matiere: 'pleine', description: undefined, taille: 'moyenne', fermable: true, libelleFermer: 'Fermer', avantFermeture: undefined, libelleVolet: 'Détails et actions' },
);
const ouvert = defineModel<boolean>('ouvert', { default: false });

const { dialogue, demanderFermeture, surFermeture, surAnnulation, surEchap, surAppui, surClic } = utiliserDialogueNatif({
  ouvert,
  fermable: () => props.fermable,
  avantFermeture: () => props.avantFermeture,
});
const blocVolet = ref<HTMLDetailsElement | null>(null);
const idTitre = `modale-titre-${useId()}`;
const idDescription = `modale-description-${useId()}`;
const classeTaille = computed(() => (props.taille === 'moyenne' ? undefined : `rk-modale-${props.taille}`));

// Un seul rendu du volet : le <details> est ouvert d'office à partir de 768 px, repliable en dessous.
watch(
  blocVolet,
  (details, _ancien, nettoyer) => {
    if (details) nettoyer(suivreVoletOuvert(details));
  },
  { flush: 'post' },
);
</script>

<template>
  <dialog
    ref="dialogue"
    class="rk-modale"
    :class="[classeTaille, { 'rk-modale-verre': matiere === 'verre', 'rk-modale-avec-volet': $slots.volet }]"
    :aria-labelledby="idTitre"
    :aria-describedby="description ? idDescription : undefined"
    @cancel="surAnnulation"
    @close="surFermeture"
    @keydown.esc="surEchap"
    @mousedown="surAppui"
    @click="surClic"
  >
    <header class="rk-modale-entete">
      <div class="rk-modale-entete-texte">
        <p v-if="$slots.surtitre || surtitre" class="rk-modale-surtitre"><slot name="surtitre">{{ surtitre }}</slot></p>
        <h2 :id="idTitre" class="rk-modale-titre"><slot name="titre">{{ titre }}</slot></h2>
      </div>
      <div v-if="$slots['entete-actions']" class="rk-modale-entete-actions"><slot name="entete-actions" /></div>
      <button v-if="fermable" type="button" class="rk-bouton-icone" :aria-label="libelleFermer" @click="demanderFermeture('bouton')"><Pictogramme nom="fermer" /></button>
    </header>
    <details v-if="$slots.volet" ref="blocVolet" class="rk-modale-volet">
      <summary><span class="rk-modale-volet-entete">{{ libelleVolet }}<span v-if="$slots['resume-volet']" class="rk-modale-volet-resume"><slot name="resume-volet" /></span></span><span class="rk-modale-volet-chevron"><Pictogramme nom="chevron" /></span></summary>
      <div class="rk-modale-volet-contenu"><slot name="volet" /></div>
    </details>
    <div class="rk-modale-corps">
      <p v-if="description" :id="idDescription" class="rk-modale-description">{{ description }}</p>
      <slot />
    </div>
    <footer v-if="$slots.pied" class="rk-modale-pied"><slot name="pied" /></footer>
  </dialog>
</template>
