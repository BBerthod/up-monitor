<script setup lang="ts">
import { computed, useId, useTemplateRef } from 'vue';
import { utiliserDialogueNatif } from './dialogue-natif';
import Pictogramme from './Pictogramme.vue';
import type { CotePanneauLateral, LargeurPanneauLateral, OrigineFermetureModale } from './types';

/**
 * Tiroir sur l'élément natif `<dialog>` ouvert par `showModal()`, qui glisse depuis la droite (ou la gauche, `cote`) : piège de focus, Échap et couche supérieure viennent du navigateur.
 * `ouvert` est contrôlé (`v-model:ouvert`). `largeur` : `moyenne` (480 px, défaut) ou `etroite` (360 px) ; sous 640 px, le panneau occupe tout l'écran.
 * Même gestion de fermeture que `Modale` : `fermable` (vrai par défaut), `avantFermeture(origine)` consultée à chaque demande de fermeture de l'utilisateur
 * (`false` la refuse, rien n'est émis ; une fermeture par le code ne la consulte pas). Le focus revient à l'élément qui l'avait à l'ouverture.
 * `cote` : `droite` (défaut) ou `gauche`. Slots : défaut (corps), `pied` (actions) et `entete` (remplace le contenu visuel du titre ; `titre` reste obligatoire
 * et sert de nom accessible, par un titre masqué).
 */
const props = withDefaults(
  defineProps<{
    titre: string;
    largeur?: LargeurPanneauLateral | undefined;
    cote?: CotePanneauLateral | undefined;
    fermable?: boolean | undefined;
    libelleFermer?: string | undefined;
    avantFermeture?: ((origine: OrigineFermetureModale) => boolean) | undefined;
  }>(),
  { largeur: 'moyenne', cote: 'droite', fermable: true, libelleFermer: 'Fermer', avantFermeture: undefined },
);
const ouvert = defineModel<boolean>('ouvert', { default: false });

const dialogue = useTemplateRef<HTMLDialogElement>('dialogue');
const { demanderFermeture, surFermeture, surAnnulation, surEchap, surAppui, surClic } = utiliserDialogueNatif({
  ouvert,
  dialogue,
  fermable: () => props.fermable,
  avantFermeture: () => props.avantFermeture,
});
const idTitre = `panneau-lateral-titre-${useId()}`;
const classes = computed(() => [props.largeur === 'moyenne' ? undefined : `rk-panneau-lateral-${props.largeur}`, props.cote === 'gauche' ? 'rk-panneau-lateral-gauche' : undefined]);
</script>

<template>
  <dialog
    ref="dialogue"
    class="rk-panneau-lateral"
    :class="classes"
    :aria-labelledby="idTitre"
    @cancel="surAnnulation"
    @close="surFermeture"
    @keydown.esc="surEchap"
    @mousedown="surAppui"
    @click="surClic"
  >
    <header class="rk-modale-entete">
      <template v-if="$slots.entete">
        <h2 :id="idTitre" class="rk-sr">{{ titre }}</h2>
        <div class="rk-panneau-lateral-entete"><slot name="entete" /></div>
      </template>
      <h2 v-else :id="idTitre" class="rk-modale-titre">{{ titre }}</h2>
      <button v-if="fermable" type="button" class="rk-bouton-icone" :aria-label="libelleFermer" @click="demanderFermeture('bouton')"><Pictogramme nom="fermer" /></button>
    </header>
    <div class="rk-modale-corps"><slot /></div>
    <footer v-if="$slots.pied" class="rk-modale-pied"><slot name="pied" /></footer>
  </dialog>
</template>
