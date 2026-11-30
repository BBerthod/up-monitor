<script setup lang="ts">
import { provide } from 'vue';
import Halos from './Halos.vue';
import Marque from './Marque.vue';
import ReliefTopo from './ReliefTopo.vue';
import ReliefVivant from './ReliefVivant.vue';
import { CLE_HORS_APPLICATION } from './hors-application';
import type { ProduitRadiank } from './types';

/**
 * Coque d'une page hors application (voir `docs/pages.md`) : fond complet (emplacement `fond`, halos et relief par défaut), colonne centrée,
 * tuile de marque de 56 px (emplacement `marque`, ou la prop `tuile`) et nom du produit, puis une carte en verre portant le `h1`, le sous-titre et le contenu.
 * Le pied (emplacement `pied` : liens légaux, bascule de thème) est rendu sur fond plein, absent sans contenu.
 * `largeur="large"` porte la carte de 400 à 560 px. L'unique `h1` de la page est `titre`.
 * Le relief par défaut est `ReliefVivant` (`relief="vivant"`) ; `relief="calme"` ou `"fixe"` monte `ReliefTopo` dans ce mode. L'emplacement `fond` l'emporte.
 */
withDefaults(
  defineProps<{
    /** Nom du produit affiché sous la tuile. */
    produit: string;
    /** Le `h1` de la page. */
    titre: string;
    sousTitre?: string | undefined;
    largeur?: 'normale' | 'large';
    /** Produit dont la tuile de marque est dessinée par défaut. Sans lui ni emplacement `marque`, aucune tuile. */
    tuile?: ProduitRadiank | 'radiank' | undefined;
    /** Relief du fond par défaut : `vivant` (canvas animé), `calme` ou `fixe` (`ReliefTopo` dans ce mode). */
    relief?: 'vivant' | 'calme' | 'fixe';
  }>(),
  { sousTitre: undefined, largeur: 'normale', tuile: undefined, relief: 'vivant' },
);
provide(CLE_HORS_APPLICATION, true);
</script>

<template>
  <div class="rk-hors-app">
    <div class="rk-fond" aria-hidden="true">
      <slot name="fond"><Halos /><ReliefVivant v-if="relief === 'vivant'" /><ReliefTopo v-else :mode="relief" /></slot>
    </div>
    <main class="rk-hors-app-principal">
      <div class="rk-hors-app-marque">
        <slot name="marque"><Marque v-if="tuile" :produit="tuile" :taille="56" /></slot>
        <p class="rk-hors-app-produit">{{ produit }}</p>
      </div>
      <div class="carte rk-hors-app-carte" :data-largeur="largeur">
        <h1 class="rk-hors-app-titre">{{ titre }}</h1>
        <p v-if="sousTitre" class="rk-hors-app-sous-titre">{{ sousTitre }}</p>
        <div class="rk-hors-app-contenu"><slot /></div>
      </div>
    </main>
    <footer v-if="$slots.pied" class="rk-hors-app-pied"><slot name="pied" /></footer>
  </div>
</template>
