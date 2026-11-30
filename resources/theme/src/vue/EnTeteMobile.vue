<script setup lang="ts">
import LienRadiank from './LienRadiank.vue';
import Marque from './Marque.vue';
import Pictogramme from './Pictogramme.vue';
import type { ProduitRadiank } from './types';

/**
 * En-tête compact de 60 px sous 1024 px : marque, rubrique et titre, actions, loupe, notifications (slot `notifications`), photo (slot `photo`, qui ouvre « Plus » ou le compte).
 * Porte l'unique `h1` de la page.
 */
withDefaults(
  defineProps<{ titre: string; rubrique?: string | undefined; produit?: ProduitRadiank | undefined; hrefAccueil?: string | undefined; libelleAccueil?: string | undefined; libelleRechercher?: string | undefined }>(),
  { rubrique: undefined, produit: 'ecryn', hrefAccueil: '/', libelleAccueil: 'Accueil', libelleRechercher: 'Rechercher' },
);
defineEmits<{ rechercher: [declencheur: HTMLElement] }>();
</script>

<template>
  <div class="rk-entete-mobile">
    <header class="entete-page entete-page-compacte">
      <LienRadiank :href="hrefAccueil" class="rk-marque-lien" :aria-label="libelleAccueil"><Marque :produit="produit" :taille="28" /></LienRadiank>
      <div class="entete-texte">
        <p v-if="rubrique" class="entete-rubrique" style="margin: 0" data-rubrique>{{ rubrique }}</p>
        <h1 class="entete-titre rk-ellipse">{{ titre }}</h1>
      </div>
      <div class="entete-actions">
        <slot name="actions" />
        <button type="button" class="rk-bouton-icone" :aria-label="libelleRechercher" aria-keyshortcuts="Meta+K Control+K" @click="$emit('rechercher', $event.currentTarget as HTMLElement)">
          <Pictogramme nom="recherche" />
        </button>
        <slot name="notifications" />
        <slot name="photo" />
      </div>
    </header>
  </div>
</template>
