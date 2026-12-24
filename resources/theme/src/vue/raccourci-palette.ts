import { onBeforeUnmount, onMounted, ref } from 'vue';
import { estRaccourciPalette } from '../charte/raccourci-palette';

/**
 * État d'ouverture d'une `PaletteCommandes` (`v-model:ouvert="ouvert"`), ouverte et refermée par ⌘K ou Ctrl+K.
 * Le raccourci est ignoré quand le focus est dans un champ éditable autre que la palette. L'écouteur est posé au montage et retiré au démontage.
 */
export function useRaccourciPalette() {
  const ouvert = ref(false);
  const ouvrir = (): void => {
    ouvert.value = true;
  };
  const fermer = (): void => {
    ouvert.value = false;
  };
  const basculer = (): void => {
    ouvert.value = !ouvert.value;
  };
  function surTouche(e: KeyboardEvent): void {
    if (!estRaccourciPalette(e, document.activeElement)) return;
    e.preventDefault();
    basculer();
  }
  onMounted(() => document.addEventListener('keydown', surTouche));
  onBeforeUnmount(() => document.removeEventListener('keydown', surTouche));
  return { ouvert, ouvrir, fermer, basculer };
}
