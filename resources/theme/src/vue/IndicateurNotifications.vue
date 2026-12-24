<script setup lang="ts">
import { computed } from 'vue';
import LienRadiank from './LienRadiank.vue';
import Pictogramme from './Pictogramme.vue';

/**
 * Indicateur de notifications : un bouton-icône discret (cloche) à la hauteur de contrôle, avec une pastille de compteur en haut à droite
 * quand `nombre > 0` (« 99+ » au-delà de 99, `critique` en couleur d'erreur). Avec `href` c'est un lien (`LienRadiank`), sinon un `<button>`
 * qui émet `ouvrir` avec le bouton cliqué. Le nom accessible porte le nombre (`libelleNombre`) ; la pastille est masquée aux lecteurs d'écran.
 */
const props = withDefaults(
  defineProps<{
    nombre?: number | undefined;
    critique?: boolean | undefined;
    href?: string | undefined;
    libelle?: string | undefined;
    libelleNombre?: ((nombre: number) => string) | undefined;
  }>(),
  { nombre: 0, critique: false, href: undefined, libelle: 'Notifications', libelleNombre: undefined },
);
defineEmits<{ ouvrir: [declencheur: HTMLElement] }>();

const nom = computed(() => (props.nombre > 0 ? (props.libelleNombre ?? ((n: number) => (n === 1 ? '1 notification' : `${n} notifications`)))(props.nombre) : props.libelle));
const affiche = computed(() => (props.nombre > 99 ? '99+' : String(props.nombre)));
</script>

<template>
  <LienRadiank v-if="href" :href="href" class="rk-bouton-icone rk-notifications" :aria-label="nom">
    <Pictogramme nom="cloche" />
    <span v-if="nombre > 0" class="rk-notifications-pastille" :class="{ 'rk-critique': critique }" aria-hidden="true">{{ affiche }}</span>
  </LienRadiank>
  <button v-else type="button" class="rk-bouton-icone rk-notifications" :aria-label="nom" @click="$emit('ouvrir', $event.currentTarget as HTMLElement)">
    <Pictogramme nom="cloche" />
    <span v-if="nombre > 0" class="rk-notifications-pastille" :class="{ 'rk-critique': critique }" aria-hidden="true">{{ affiche }}</span>
  </button>
</template>
