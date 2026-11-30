import { computed, isRef, ref, toValue, watch, type MaybeRefOrGetter, type Ref } from 'vue';
import { libellePlage, paginer, trierLignes, type OptionsTriLocal } from '../charte/tableau-local';
import type { TriTableau } from './types';

export type OptionsTableauLocalVue<T> = OptionsTriLocal<T> & {
  triInitial?: TriTableau | null | undefined;
  /** Lignes par page (20 par défaut) ; une `ref` permet un sélecteur de taille. */
  parPage?: MaybeRefOrGetter<number> | undefined;
};

/**
 * Tri et pagination côté client d'un `Tableau` : `v-model:tri="tri"` et `v-model:page="page"` se branchent directement,
 * `lignesAffichees` va dans `:lignes`, `nombrePages` dans `Pagination`. `plage` est le libellé « 1–20 sur 134 ».
 * La page revient à 1 quand `tri` ou `parPage` change ; quand les lignes changent de nombre, elle est rebornée.
 * Pour de gros volumes ou une pagination par lien, trier et paginer côté serveur.
 */
export function useTableauLocal<T>(lignes: MaybeRefOrGetter<readonly T[]>, options: OptionsTableauLocalVue<T> = {}) {
  const tri: Ref<TriTableau | null> = ref(options.triInitial ?? null);
  const page = ref(1);
  const parPageCourant = options.parPage ?? 20;
  // Une `ref` fournie sert telle quelle (écrivable) ; une valeur ou un getter alimente une `ref` locale.
  const parPage: Ref<number> = isRef(parPageCourant) ? parPageCourant : ref(toValue(parPageCourant));
  if (!isRef(parPageCourant)) watch(() => toValue(parPageCourant), (n) => { parPage.value = n; });
  const triees = computed(() => trierLignes(toValue(lignes), tri.value, options));
  const decoupe = computed(() => paginer(triees.value, page.value, parPage.value));
  watch([tri, parPage], () => { page.value = 1; });
  watch(() => decoupe.value.page, (courante) => { if (page.value !== courante) page.value = courante; });
  return {
    tri,
    page,
    parPage,
    lignesAffichees: computed(() => decoupe.value.lignes),
    nombrePages: computed(() => decoupe.value.nombrePages),
    plage: computed(() => libellePlage(decoupe.value)),
    total: computed(() => decoupe.value.total),
  };
}
