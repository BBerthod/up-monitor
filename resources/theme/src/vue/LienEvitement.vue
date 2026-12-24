<script setup lang="ts">
/**
 * Lien d'évitement : premier élément focalisable de la page, invisible tant qu'il n'a pas le focus, qui saute la navigation vers `cible`.
 * À placer au début de `<body>` ou de la page. `CoqueRadiank` le rend déjà.
 * `cible` : ancre de la zone de contenu (`#contenu` par défaut, l'id du `<main>` de `CoqueRadiank`) ; `libelle` : texte du lien.
 */
withDefaults(defineProps<{ cible?: string; libelle?: string }>(), { cible: '#contenu', libelle: 'Aller au contenu' });
</script>

<template>
  <a :href="cible" class="rk-evitement">{{ libelle }}</a>
</template>
