<script setup lang="ts">
import { SIGNES } from '../charte/logo';
import LienRadiank from './LienRadiank.vue';
import Marque from './Marque.vue';
import Pictogramme from './Pictogramme.vue';
import type { ApplicationCoque, ProduitRadiank } from './types';

const props = withDefaults(defineProps<{
  applications: readonly ApplicationCoque[];
  replie?: boolean | undefined;
  libelle?: string | undefined;
  libelleIndisponible?: string | undefined;
}>(), { libelle: 'Applications', libelleIndisponible: 'bientôt' });
const emit = defineEmits<{ application: [id: string] }>();
const mention = (app: ApplicationCoque) => app.mention ?? (app.indisponible ? props.libelleIndisponible : undefined);
const nom = (app: ApplicationCoque) => mention(app) ? `${app.nom}, ${mention(app)}` : app.nom;
</script>

<template>
  <div class="rk-applications" role="group" :aria-label="libelle">
    <component
      v-for="app in applications"
      :key="app.id"
      :is="app.href !== undefined && !app.indisponible ? LienRadiank : 'button'"
      v-bind="app.href !== undefined && !app.indisponible
        ? { href: app.href, actif: false }
        : { type: 'button', disabled: app.indisponible }"
      class="menu-lien rk-application"
      :aria-current="app.courante ? 'true' : undefined"
      :aria-disabled="app.indisponible || undefined"
      :aria-label="replie ? nom(app) : undefined" :title="replie ? nom(app) : undefined"
      @click="app.href === undefined && !app.indisponible && emit('application', app.id)">
      <span class="rk-appli-icone" aria-hidden="true"
        :style="{
          background: `color-mix(in srgb, var(--teinte-${app.teinte ?? 'ardoise'}) 10%, var(--surface))`,
          color: `var(--teinte-${app.teinte ?? 'ardoise'}-texte)`
        }">
        <span v-if="app.icone" class="rk-icone" aria-hidden="true"
          style="display:inline-grid;place-items:center"><component :is="app.icone" /></span>
        <Marque v-else-if="Object.hasOwn(SIGNES, app.id)"
          :produit="app.id as ProduitRadiank" variante="signe" :taille="20" />
        <Pictogramme v-else nom="grille" />
      </span>
      <span v-if="!replie" class="rk-libelle">{{ app.nom }}</span>
      <span v-if="!replie && mention(app)" class="menu-compteur">{{ mention(app) }}</span>
    </component>
    <div class="rsep" role="presentation" />
  </div>
</template>
