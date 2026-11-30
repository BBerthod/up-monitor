<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { abonnerModales, modaleDuDessus } from '../charte/modales-ouvertes';
import ToastElement from './ToastElement.vue';
import { useToasts } from './toasts';

/**
 * Zone d'affichage des notifications de `useToasts()` : à monter une fois, près de la racine de l'application.
 * Les notifications n'expirent que tant qu'elle est montée.
 * Tant qu'une modale est ouverte, la zone se rend dans son `<dialog>` (popover manuel, couche supérieure) : le reste de la page est inerte, pas elle.
 */
// La racine est un Teleport : les attributs reçus (class, id…) sont posés à la main sur la zone.
defineOptions({ inheritAttrs: false });
withDefaults(defineProps<{ position?: 'bas-droite' | 'haut-droite' | undefined; libelle?: string | undefined; libelleFermer?: string | undefined }>(), { position: 'bas-droite', libelle: 'Notifications', libelleFermer: 'Fermer' });
const { toasts, retirer } = useToasts();

// La modale du dessus : `Teleport` déplace les nœuds sans les remonter, les minuteries des notifications continuent.
const dessus = shallowRef<HTMLDialogElement | null>(modaleDuDessus());
const zone = ref<HTMLElement | null>(null);
let desabonner: (() => void) | undefined;

// Une fois dans le DOM du dialogue, la zone est affichée en popover (garde pour les environnements sans API popover).
function afficher(): void {
  const el = zone.value;
  if (dessus.value && el && typeof el.showPopover === 'function') el.showPopover();
}
watch(dessus, afficher, { flush: 'post' });
onMounted(() => {
  // Abonnement côté navigateur seulement (aucun onMounted au rendu serveur).
  desabonner = abonnerModales(() => {
    dessus.value = modaleDuDessus();
  });
  // Une modale a pu s'ouvrir ou se fermer entre la création du composant et cet abonnement.
  dessus.value = modaleDuDessus();
  afficher();
});
onBeforeUnmount(() => desabonner?.());
</script>

<template>
  <Teleport :to="dessus" :disabled="!dessus">
    <div v-bind="$attrs" ref="zone" class="rk-toasts" :class="{ 'rk-toasts-haut': position === 'haut-droite' }" :popover.attr="dessus ? 'manual' : undefined" role="region" :aria-label="libelle">
      <ToastElement v-for="t in toasts" :key="t.id" :toast="t" :libelle-fermer="libelleFermer" @retirer="retirer" />
    </div>
  </Teleport>
</template>
