<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch, type Component } from 'vue';
import { suivreDebord, type SuiviDebord } from '../charte/debord-onglets';
import LienRadiank from './LienRadiank.vue';
/** Navigation de réglages contrôlée par l'application. */
const props = withDefaults(defineProps<{
  sections: { id: string; libelle: string; icone?: Component | undefined }[];
  sectionActive: string | null;
  hrefSection?: ((id: string) => string) | undefined;
  /** Libellé de secours de la navigation quand le titre et libelleNavigation sont absents. */
  libelleRetour?: string | undefined;
  /** `null` : aucun `h1` (l'application affiche déjà le titre). */
  titre?: string | null | undefined;
  /** Nom accessible de la `nav` ; absent, `titre`, puis `libelleRetour` (« Réglages » par défaut). */
  libelleNavigation?: string | undefined;
  /** @deprecated Le bouton de retour a été retiré. Cette adresse est ignorée. */
  hrefRetour?: string | undefined;
}>(), { titre: 'Réglages', libelleRetour: 'Réglages' });
defineEmits<{
  section: [id: string];
  /** @deprecated La navigation de section reste visible. L’événement n’est plus émis. */
  retour: [];
}>();
const liste = ref<HTMLElement>();
let suivi: SuiviDebord | undefined;
onMounted(() => { if (liste.value) suivi = suivreDebord(liste.value); });
onBeforeUnmount(() => suivi?.arreter());
watch(() => props.sections.map((s) => s.id), () => suivi?.mesurer(), { flush: 'post' });
</script>
<template>
  <div class="rk-reglages" :data-vue="sectionActive === null ? 'liste' : 'section'">
    <h1 v-if="titre !== null" class="rk-reglages-titre">{{ titre }}</h1>
    <div class="rk-reglages-disposition">
      <nav class="rk-reglages-navigation" :aria-label="libelleNavigation ?? titre ?? libelleRetour">
        <ul ref="liste" class="rk-reglages-liste rk-onglets-liste" role="list">
          <li v-for="s in sections" :key="s.id">
            <component :is="hrefSection ? LienRadiank : 'button'" :href="hrefSection?.(s.id)"
              :actif="hrefSection ? s.id === sectionActive : undefined" class="rk-reglages-lien rk-onglet"
              :type="hrefSection ? undefined : 'button'" :aria-current="s.id === sectionActive ? 'page' : undefined"
              @click="$emit('section', s.id)">
              <component :is="s.icone" v-if="s.icone" class="rk-icone" aria-hidden="true" focusable="false" />
              {{ s.libelle }}
            </component>
          </li>
        </ul>
      </nav>
      <div v-if="sectionActive !== null" class="rk-reglages-contenu"><slot /></div>
    </div>
  </div>
</template>
