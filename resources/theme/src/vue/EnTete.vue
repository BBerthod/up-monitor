<script setup lang="ts">
import FilAriane from './FilAriane.vue';
import type { EtapeFil } from './types';
import type { Component } from 'vue';

/**
 * En-tête de page d'ordinateur (1024 px et plus ; en dessous c'est `EnTeteMobile`). Porte l'unique `h1` de la page.
 * Le slot historique `centre` conserve sa disposition.
 */
defineProps<{ fil?: readonly EtapeFil[] | undefined; libelleFilAriane?: string | undefined; titre: string; rubrique?: string | undefined; icone?: Component | undefined; sousTitre?: string | undefined }>();
</script>

<template>
  <div class="rk-entete">
    <header class="entete-page" :class="{
      'entete-page-centre': $slots.centre && !$slots.recherche,
      'entete-page-recherche': $slots.recherche,
    }">
      <FilAriane v-if="fil?.length" :fil="fil" :titre="titre" :libelle="libelleFilAriane" />
      <div v-else class="entete-gauche">
        <span v-if="icone" class="entete-tuile" aria-hidden="true"><component :is="icone" class="rk-icone" focusable="false" /></span>
        <div class="entete-texte">
          <p v-if="rubrique" class="entete-rubrique" style="margin: 0" data-rubrique>{{ rubrique }}</p>
          <div class="entete-ligne">
            <h1 class="rk-ellipse">{{ titre }}</h1>
            <span v-if="sousTitre" class="entete-sous">{{ sousTitre }}</span>
          </div>
        </div>
      </div>
      <div v-if="$slots.recherche" class="entete-recherche"><slot name="recherche" /></div>
      <div v-else-if="$slots.centre" class="entete-centre"><slot name="centre" /></div>
      <div class="entete-actions">
        <slot name="actions" />
        <slot name="notifications" />
        <slot name="panneau-bascule" />
        <slot name="compte" />
      </div>
    </header>
  </div>
</template>
