<script setup lang="ts">
import { Comment, Fragment, Text, h, useSlots, type VNode } from 'vue';

/** Liste native de `LigneGeree` ; sans ligne, affiche le slot `vide`. */
const slots = useSlots();
function avecContenu(noeuds: VNode[]): boolean {
  return noeuds.some((n) => n.type !== Comment && (n.type === Fragment ? avecContenu(n.children as VNode[]) : n.type !== Text || String(n.children).trim() !== ''));
}
// Lecture du slot pendant le rendu : suit les v-if et les v-for vides, sans double évaluation.
const Contenu = () => {
  const lignes = slots.default?.() ?? [];
  return avecContenu(lignes) ? h('ul', { class: 'rk-liste-geree' }, lignes) : h('div', { class: 'rk-liste-geree-vide' }, slots.vide?.());
};
</script>
<template><Contenu /></template>
