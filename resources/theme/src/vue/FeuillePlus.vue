<script setup lang="ts">
import { watch } from 'vue';
import { modaleDuDessus } from '../charte/modales-ouvertes';

/**
 * Conteneur du panneau « Plus » du mobile (sous 1024 px) : un voile transparent sous la barre d'onglets, qui garde ses clics, et une feuille posée
 * juste au-dessus d'elle. Le slot reçoit `PanneauPlus` et le compte de l'application. Fermée, elle ne rend rien. Échap et un clic sur le voile la ferment
 * (`update:ouvert` avec `false`) ; Échap rend le focus à l'ouvreur actionné (l'élément focalisé à l'ouverture qui porte `aria-controls="<id>"`), sinon au
 * premier bouton ouvreur visible (`[aria-controls="<id>"]`) ; le voile laisse le focus où il est.
 * Une modale ouverte (`Modale`, `ModaleConfirmation`) rend la feuille inerte : Échap, déjà annulé ou destiné à la modale, ne la ferme pas et n'est pas annulé
 * (sinon le navigateur ne fermerait pas la modale). Rien n'est
 * déplacé à l'ouverture : l'ouvreur porte `aria-expanded`, c'est l'application qui le pose. La fermeture au changement de route reste à l'application.
 * Conseil : rendre la feuille après la barre d'onglets dans le document (par exemple juste après `CoqueRadiank`, la position étant fixe), pour que Tab,
 * depuis l'onglet « Plus » ouvert, entre dans la feuille.
 */
const props = withDefaults(defineProps<{
  ouvert: boolean;
  /** Identifiant de la feuille, repris par `aria-controls` de l'ouvreur (« menu-plus » par défaut, comme `plusControle` de la coque). */
  id?: string | undefined;
}>(), { id: 'menu-plus' });
const emit = defineEmits<{ 'update:ouvert': [ouvert: boolean] }>();

/** L'ouvreur réellement actionné à l'ouverture, au clic comme au clavier ; oublié à la fermeture. */
let ouvreurMemorise: HTMLElement | undefined;

/** Le premier ouvreur visible, en repli : l'onglet « Plus » et la photo de l'en-tête peuvent être affichés tous les deux. */
function ouvreurVisible(): HTMLElement | undefined {
  return [...document.querySelectorAll<HTMLElement>(`[aria-controls="${props.id}"]`)].find((el) => el.offsetParent !== null);
}
function fermer(): void {
  emit('update:ouvert', false);
}
function touche(e: KeyboardEvent): void {
  if (e.key !== 'Escape' || e.defaultPrevented || modaleDuDessus() !== null) return;
  e.preventDefault();
  fermer();
  const memorise = ouvreurMemorise;
  (memorise && memorise.isConnected && memorise.offsetParent !== null ? memorise : ouvreurVisible())?.focus();
}
watch(() => props.ouvert, (ouvert, _, nettoyer) => {
  if (!ouvert) return;
  const actif = document.activeElement;
  ouvreurMemorise = actif instanceof HTMLElement && actif.getAttribute('aria-controls') === props.id ? actif : undefined;
  document.addEventListener('keydown', touche);
  nettoyer(() => {
    document.removeEventListener('keydown', touche);
    ouvreurMemorise = undefined;
  });
}, { immediate: true });
</script>

<template>
  <template v-if="ouvert">
    <div class="rk-feuille-plus-voile" aria-hidden="true" @click="fermer" />
    <div :id="id" class="rk-feuille-plus"><slot /></div>
  </template>
</template>
