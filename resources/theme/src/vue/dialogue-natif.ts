import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue';
import { memoriserFocus } from '../charte/clavier';
import { poserCompensationDefilement } from '../charte/compensation-defilement';
import { inscrireModale, modaleDuDessus, retirerModale } from '../charte/modales-ouvertes';
import type { OrigineFermetureModale } from './types';

export interface OptionsDialogueNatif {
  /** Valeur contrôlée (`defineModel`) : le composable la met à `false` quand l'utilisateur ferme. */
  ouvert: Ref<boolean>;
  /** Référence du `<dialog>` (`useTemplateRef`, `ref="dialogue"` dans le template). */
  dialogue: Readonly<Ref<HTMLDialogElement | null>>;
  fermable: () => boolean | undefined;
  avantFermeture: () => ((origine: OrigineFermetureModale) => boolean) | undefined;
}

/**
 * Comportement commun de `Modale` et de `PanneauLateral`, sur l'élément natif `<dialog>` ouvert par `showModal()` : suit `ouvert`,
 * rend le focus à l'élément qui l'avait à l'ouverture, inscrit le dialogue au registre des modales ouvertes, et décide des demandes de fermeture
 * de l'utilisateur (refusées si `fermable` est faux ou si `avantFermeture` rend `false`). `demanderFermeture` sert au bouton de fermeture.
 * Les `sur…` se posent sur le `<dialog>` ; `dialogue` est la référence qu'il reçoit en option.
 */
export function utiliserDialogueNatif({ ouvert, dialogue, fermable, avantFermeture }: OptionsDialogueNatif) {
  let retourFocus: (() => void) | null = null;
  let debutSurVoile = false;

  function rendreFocus(): void {
    retourFocus?.();
    retourFocus = null;
  }
  function synchroniser(): void {
    const d = dialogue.value;
    if (!d) return;
    if (ouvert.value && !d.open) {
      retourFocus = memoriserFocus();
      // Premier dialogue de la charte : la largeur de la barre de défilement se mesure avant que le verrou ne la retire.
      if (modaleDuDessus() === null) poserCompensationDefilement();
      // Garde pour les environnements sans <dialog> complet.
      if (typeof d.showModal === 'function') d.showModal();
      else d.setAttribute('open', '');
      inscrireModale(d);
    } else if (!ouvert.value && d.open) {
      retirerModale(d);
      if (typeof d.close === 'function') d.close();
      else d.removeAttribute('open');
      rendreFocus();
    }
  }
  function surFermeture(): void {
    if (dialogue.value) retirerModale(dialogue.value);
    if (ouvert.value) ouvert.value = false;
    rendreFocus();
  }
  // Demande de fermeture de l'utilisateur : refusée si le dialogue n'est pas fermable ou si `avantFermeture` rend `false`.
  function demanderFermeture(origine: OrigineFermetureModale): void {
    if (!fermable()) return;
    const avant = avantFermeture();
    if (avant && !avant(origine)) return;
    ouvert.value = false;
  }
  // Autres demandes de fermeture (geste retour…) : Échap passe par surEchap.
  function surAnnulation(e: Event): void {
    const avant = avantFermeture();
    if (!fermable() || (avant && !avant('echap'))) e.preventDefault();
  }
  // Chrome ferme au second Échap même si `cancel` est annulé : la touche est toujours retenue, la décision est prise ici.
  // Un Échap déjà consommé par un élément du corps (liste déroulante…) ne demande pas la fermeture.
  function surEchap(e: KeyboardEvent): void {
    if (e.defaultPrevented) return;
    e.preventDefault();
    demanderFermeture('echap');
  }
  function surAppui(e: MouseEvent): void {
    debutSurVoile = e.target === dialogue.value;
  }
  function surClic(e: MouseEvent): void {
    const surVoile = e.target === dialogue.value && debutSurVoile;
    debutSurVoile = false;
    if (surVoile) demanderFermeture('voile');
  }

  watch(ouvert, synchroniser, { flush: 'post' });
  onMounted(synchroniser);
  onBeforeUnmount(() => {
    if (dialogue.value) retirerModale(dialogue.value);
  });

  return { demanderFermeture, surFermeture, surAnnulation, surEchap, surAppui, surClic };
}
