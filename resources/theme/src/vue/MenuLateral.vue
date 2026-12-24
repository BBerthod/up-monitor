<script setup lang="ts">
import { computed, onMounted, ref, useId, watch } from 'vue';
import BoutonRecherche from './BoutonRecherche.vue';
import LienRadiank from './LienRadiank.vue';
import { utiliserLienRadiank } from './lien';
import SelecteurAppli from './SelecteurAppli.vue';
import Marque from './Marque.vue';
import Pictogramme from './Pictogramme.vue';
import type { ApplicationCoque, EntreeNav, ProduitRadiank } from './types';

type LibellesMenu = { menu: string; navigation: string; rechercher: string; accueil: string; critique: string };

const NOMS: Record<ProduitRadiank, string> = { radiank: 'Radiank', ecryn: 'Ecryn', up: 'Up', tascinx: 'Tascinx' };

/**
 * Menu latéral (1024 px et plus), construit par données. Les entrées se rangent par `rubrique`, dans l'ordre de `rubriques` ;
 * une rubrique sans entrée n'apparaît pas, et les entrées sans rubrique (ou hors liste) ouvrent la navigation sans titre.
 * Chaque rubrique titrée se replie (`rubriquesRepliables`, vrai par défaut) : l'état est mémorisé dans `localStorage` (`rk:menu:rubriques:<produit>`),
 * la rubrique qui contient la page courante reste ouverte et un repli porte la somme des compteurs de ses entrées sur son titre.
 * `rubriquesOuvertes="courante"` : tant que rien n'est mémorisé, seule la rubrique de la page courante est ouverte.
 * `replie` : 64 px, icônes seules, le libellé reste le nom accessible. Slots `espace`, `recherche` (remplace le champ par défaut) et `pied`,
 * tous trois reçoivent `{ replie }`. Le lien « marque » pointe vers `hrefAccueil`.
 */
const props = withDefaults(
  defineProps<{
    applications?: readonly ApplicationCoque[] | undefined;
    libelleApplications?: string | undefined;
    libelleApplicationIndisponible?: string | undefined;
    produit: ProduitRadiank;
    entrees: EntreeNav[];
    rubriques?: string[] | undefined;
    replie?: boolean | undefined;
    etiquette?: string | undefined;
    hrefAccueil?: string | undefined;
    libelles?: Partial<LibellesMenu> | undefined;
    /** Rubriques titrées repliables (défaut) ; faux, elles restent des titres fixes. Sans effet quand le menu est replié en icônes. */
    rubriquesRepliables?: boolean | undefined;
    /**
     * Rubriques ouvertes tant que la personne n'en a basculé aucune : `toutes` (défaut) ou `courante`, celle de la page
     * courante seulement. Un premier clic mémorise l'état affiché, qui prime ensuite.
     */
    rubriquesOuvertes?: 'toutes' | 'courante' | undefined;
    /** Ne rend aucun déclencheur de recherche dans le menu (ni le champ par défaut, ni le slot `recherche`) : la coque le place ailleurs. */
    sansRecherche?: boolean | undefined;
  }>(),
  {
    rubriques: undefined, replie: false, etiquette: undefined, hrefAccueil: '/', libelles: undefined,
    rubriquesRepliables: true, rubriquesOuvertes: 'toutes', sansRecherche: false,
  },
);
defineEmits<{ application: [id: string]; rechercher: [declencheur: HTMLElement] }>();

const idBase = useId();
const textes = computed<LibellesMenu>(() => ({
  menu: 'Menu latéral',
  navigation: 'Navigation principale',
  rechercher: 'Rechercher',
  accueil: `${NOMS[props.produit]}, accueil`,
  critique: 'critique',
  ...props.libelles,
}));

const lien = utiliserLienRadiank();

/**
 * Titres des rubriques repliées, mémorisés par produit ; `null` tant que rien n'est mémorisé
 * (`rubriquesOuvertes` décide).
 * Lu après le montage : le rendu serveur et le premier rendu client restent identiques.
 */
const repliees = ref<string[] | null>(null);
const cleStockage = computed(() => `rk:menu:rubriques:${props.produit}`);
function lireStockage(): string[] | null {
  try {
    const valeur: unknown = JSON.parse(localStorage.getItem(cleStockage.value) ?? 'null');
    return Array.isArray(valeur) ? valeur.filter((t): t is string => typeof t === 'string') : null;
  } catch {
    return null;
  }
}
function ecrireStockage(titres: string[]): void {
  try {
    localStorage.setItem(cleStockage.value, JSON.stringify(titres));
  } catch {
    /* stockage absent ou plein : le repli vaut pour la session */
  }
}

const groupes = computed(() => {
  const ordre = props.rubriques ?? [...new Set(props.entrees.flatMap((e) => (e.rubrique ? [e.rubrique] : [])))];
  const sansRubrique = props.entrees.filter((e) => !e.rubrique || !ordre.includes(e.rubrique));
  return [
    { titre: null as string | null, id: `${idBase}-sans`, liens: sansRubrique },
    ...ordre.map((titre, i) => ({ titre, id: `${idBase}-${i}`, liens: props.entrees.filter((e) => e.rubrique === titre) })),
  ]
    .filter((g) => g.liens.length > 0)
    .map((g) => {
      const repliable = props.rubriquesRepliables && !props.replie && g.titre !== null;
      const actif = g.liens.some((e) => lien.actif?.(e.href) ?? false);
      const memoire = repliees.value;
      const ouvert = !repliable || actif
        || (memoire === null ? props.rubriquesOuvertes !== 'courante' : !memoire.includes(g.titre as string));
      return {
        ...g,
        repliable,
        actif,
        ouvert,
        idListe: `${g.id}-liste`,
        // Compteur reporté sur le titre d'une rubrique repliée : somme des badges, critique si l'un l'est.
        total: ouvert ? 0 : g.liens.reduce((n, e) => n + (e.badge ?? 0), 0),
        critique: g.liens.some((e) => (e.badge ?? 0) > 0 && e.critique),
      };
    });
});

/** La rubrique de la page courante ne se masque pas : si elle était repliée, elle se rouvre (et le stockage suit). */
const titresActifs = computed(() => groupes.value.filter((g) => g.repliable && g.actif).map((g) => g.titre as string));
function rouvrirActives(): void {
  if (repliees.value === null) return;
  const reste = repliees.value.filter((t) => !titresActifs.value.includes(t));
  if (reste.length === repliees.value.length) return;
  repliees.value = reste;
  ecrireStockage(reste);
}
onMounted(() => {
  repliees.value = lireStockage();
  rouvrirActives();
});
watch(titresActifs, rouvrirActives);

function basculer(titre: string, actif: boolean): void {
  if (actif) return;
  // Premier clic sans mémoire : on part de l'état affiché.
  const base = repliees.value ?? groupes.value.filter((g) => g.repliable && !g.ouvert).map((g) => g.titre as string);
  const suivant = base.includes(titre) ? base.filter((t) => t !== titre) : [...base, titre];
  repliees.value = suivant;
  ecrireStockage(suivant);
}
</script>

<template>
  <aside :aria-label="textes.menu" class="menu-lateral rk-menu" :class="{ 'rk-menu-replie': replie }">
    <SelecteurAppli v-if="applications?.length" :applications="applications" :replie="replie" :libelle="libelleApplications" :libelle-indisponible="libelleApplicationIndisponible" @application="$emit('application', $event)" />
    <div v-if="!applications?.length" class="menu-marque">
      <LienRadiank :href="hrefAccueil" :aria-label="textes.accueil" style="display: flex; align-items: center; gap: 10px; color: var(--texte); text-decoration: none">
        <Marque :produit="produit" :taille="30" />
        <span v-if="!replie" class="menu-nom">{{ NOMS[produit] }}</span>
      </LienRadiank>
      <span v-if="etiquette && !replie" class="menu-etiquette">{{ etiquette }}</span>
    </div>

    <slot name="espace" :replie="replie" />

    <slot v-if="!sansRecherche" name="recherche" :replie="replie">
      <BoutonRecherche :libelle="textes.rechercher" :titre="replie ? textes.rechercher : undefined" @rechercher="(el) => $emit('rechercher', el)" />
    </slot>

    <div class="rk-menu-defilement">
      <nav :aria-label="textes.navigation">
        <div v-for="g in groupes" :key="g.id" class="menu-groupe">
          <button
            v-if="g.titre && g.repliable"
            :id="g.id"
            type="button"
            class="menu-rubrique rk-menu-groupe-titre rk-menu-rubrique-bouton"
            :aria-expanded="g.ouvert"
            :aria-controls="g.idListe"
            :aria-disabled="g.actif ? 'true' : undefined"
            @click="basculer(g.titre, g.actif)"
          >
            <span class="rk-menu-rubrique-texte">{{ g.titre }}</span>
            <span v-if="g.total > 0" class="menu-compteur" :class="{ 'rk-critique': g.critique }">
              <span class="menu-compteur-texte">{{ g.total }}</span><span v-if="g.critique"
                class="rk-sr">, {{ textes.critique }}</span>
            </span>
            <span class="rk-menu-chevron" aria-hidden="true"><Pictogramme nom="chevron" /></span>
          </button>
          <p v-else-if="g.titre" :id="g.id" class="menu-rubrique rk-menu-groupe-titre">{{ g.titre }}</p>
          <ul :id="g.repliable ? g.idListe : undefined" class="rk-menu-liste" :aria-labelledby="g.titre ? g.id : undefined" :hidden="!g.ouvert">
            <li v-for="e in g.liens" :key="e.href">
              <LienRadiank :href="e.href" class="menu-lien rk-menu-lien" :title="replie ? e.libelle : undefined">
                <component :is="e.icone" v-if="e.icone" class="rk-icone" aria-hidden="true" focusable="false" />
                <span class="rk-libelle">{{ e.libelle }}</span>
                <span v-if="(e.badge ?? 0) > 0" class="menu-compteur" :class="{ 'rk-critique': e.critique }">
                  <template v-if="e.libelleBadge">
                    <span class="menu-compteur-texte" aria-hidden="true">{{ e.badge }}</span>
                    <span class="rk-sr">{{ e.libelleBadge }}</span>
                  </template>
                  <template v-else>
                    <span class="menu-compteur-texte">{{ e.badge }}</span><span v-if="e.critique"
                      class="rk-sr">, {{ textes.critique }}</span>
                  </template>
                </span>
              </LienRadiank>
            </li>
          </ul>
        </div>
      </nav>
    </div>

    <div class="menu-pied"><slot name="pied" :replie="replie" /></div>
  </aside>
</template>
