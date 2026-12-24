import { inject, type InjectionKey, type Ref } from 'vue';

/** État partagé entre `MenuActions` et ses `VueMenu`, `GroupeMenu` et `EntreeMenu`. */
export type ContexteMenuActions = {
  /** Vue affichée : `null` pour la vue principale. */
  vue: Ref<string | null>;
  libelleRetour: Ref<string>;
  ouvrirVue: (id: string) => void;
  retour: () => void;
  fermer: (rendreFocus: boolean) => void;
};

export const CLE_MENU_ACTIONS: InjectionKey<ContexteMenuActions> = Symbol('menu-actions');
/** Vrai sous une `VueMenu` : ses entrées s'affichent même quand la vue principale est masquée. */
export const CLE_DANS_VUE_MENU: InjectionKey<boolean> = Symbol('menu-actions-vue');

export function utiliserMenuActions(): ContexteMenuActions {
  const menu = inject(CLE_MENU_ACTIONS, null);
  if (menu === null) throw new Error('VueMenu, GroupeMenu et EntreeMenu se placent dans un MenuActions.');
  return menu;
}
