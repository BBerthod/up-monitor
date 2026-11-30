<script setup lang="ts">
import type { Component } from 'vue';
import LienRadiank from './LienRadiank.vue';
import Bouton from './Bouton.vue';
import Pictogramme from './Pictogramme.vue';
/** Navigation de réglages contrôlée par l'application ; `null` présente la liste sur mobile. */
withDefaults(defineProps<{
  sections: { id: string; libelle: string; icone?: Component | undefined }[];
  sectionActive: string | null;
  hrefSection?: ((id: string) => string) | undefined;
  libelleRetour?: string | undefined;
  /** `null` : aucun `h1` (l'application affiche déjà le titre). */
  titre?: string | null | undefined;
  /** Nom accessible de la `nav` ; absent, `titre`, puis `libelleRetour` (« Réglages » par défaut). */
  libelleNavigation?: string | undefined;
  hrefRetour?: string | undefined;
}>(), { titre: 'Réglages', libelleRetour: 'Réglages' });
defineEmits<{ section: [id: string]; retour: [] }>();
</script>
<template>
  <div class="rk-reglages" :data-vue="sectionActive === null ? 'liste' : 'section'">
    <h1 v-if="titre !== null" class="rk-reglages-titre">{{ titre }}</h1>
    <div class="rk-reglages-disposition">
      <nav class="rk-reglages-navigation" :aria-label="libelleNavigation ?? titre ?? libelleRetour">
        <ul class="rk-reglages-liste"><li v-for="s in sections" :key="s.id"><component :is="hrefSection ? LienRadiank : 'button'" :href="hrefSection?.(s.id)" :actif="hrefSection ? s.id === sectionActive : undefined" class="rk-reglages-lien" :type="hrefSection ? undefined : 'button'" :aria-current="s.id === sectionActive ? 'page' : undefined" @click="$emit('section', s.id)"><component :is="s.icone" v-if="s.icone" class="rk-icone" aria-hidden="true" focusable="false" />{{ s.libelle }}<span class="rk-reglages-chevron"><Pictogramme nom="chevron" /></span></component></li></ul>
      </nav>
      <div v-if="sectionActive !== null" class="rk-reglages-contenu"><Bouton class="rk-reglages-retour" v-bind="hrefRetour !== undefined ? { href: hrefRetour } : {}" variante="discret" @click="$emit('retour')"><template #icone-avant><Pictogramme nom="chevron" /></template>{{ libelleRetour }}</Bouton><slot /></div>
    </div>
  </div>
</template>
