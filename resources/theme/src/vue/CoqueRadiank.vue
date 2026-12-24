<script setup lang="ts">
import { computed, type Component } from 'vue';
import BarreOnglets from './BarreOnglets.vue';
import BoutonRecherche from './BoutonRecherche.vue';
import EnTete from './EnTete.vue';
import EnTeteMobile from './EnTeteMobile.vue';
import IndicateurNotifications from './IndicateurNotifications.vue';
import LienEvitement from './LienEvitement.vue';
import MenuLateral from './MenuLateral.vue';
import type { ApplicationCoque, EtapeFil, ActionFlottante, EntreeNav, LibellesCoque, NotificationsCoque, PositionRecherche, ProduitRadiank } from './types';

/**
 * Coque d'une page applicative (voir `docs/pages.md`) : fond uni, menu latéral (1024 px et plus), en-tête de page,
 * en-tête compact et barre d'onglets (en dessous), puis le contenu dans `<main id="contenu">`.
 * La zone `#actions-page` de l'en-tête accueille les `ActionsPage` de la page ; le slot `actions` ajoute des actions à côté (en-têtes d'ordinateur et mobile).
 * La barre d'onglets garde ses quatre premières entrées ; `plus` part avec le reste, l'application ouvre son menu.
 * `recherche` place le déclencheur ⌘K dans l'en-tête (défaut), dans le menu ou nulle part sur ordinateur.
 * Le slot `recherche` le remplace dans ces deux positions. `recherche-mobile` remplace la loupe mobile.
 * `notifications` rend l'indicateur après la recherche. `contenu-notifications` remplace cet indicateur.
 * l'événement `notifications` part du bouton quand `href` est absent.
 */
const props = withDefaults(
  defineProps<{
    applications?: readonly ApplicationCoque[] | undefined;
    fil?: readonly EtapeFil[] | undefined;
    actionFlottante?: ActionFlottante | undefined;
    produit: ProduitRadiank;
    entrees: EntreeNav[];
    titre: string;
    rubrique?: string | undefined;
    icone?: Component | undefined;
    sousTitre?: string | undefined;
    rubriques?: string[] | undefined;
    replie?: boolean | undefined;
    /** Rubriques du menu latéral repliables (défaut) ; voir `MenuLateral`. */
    rubriquesRepliables?: boolean | undefined;
    /** Rubriques ouvertes tant que rien n'est mémorisé : `toutes` (défaut) ou `courante` ; voir `MenuLateral`. */
    rubriquesOuvertes?: 'toutes' | 'courante' | undefined;
    /** Position du déclencheur de recherche. */
    recherche?: PositionRecherche | undefined;
    /** Indicateur de notifications des en-têtes. */
    notifications?: NotificationsCoque | undefined;
    etiquette?: string | undefined;
    hrefAccueil?: string | undefined;
    libellePlus?: string | undefined;
    plusOuvert?: boolean | undefined;
    plusActif?: boolean | undefined;
    plusControle?: string | undefined;
    libelleEvitement?: string | undefined;
    /** Libellés relayés au menu latéral, à l'en-tête mobile et à la barre d'onglets. */
    libelles?: LibellesCoque | undefined;
  }>(),
  {
    rubrique: undefined,
    icone: undefined,
    sousTitre: undefined,
    rubriques: undefined,
    replie: false,
    rubriquesRepliables: true,
    rubriquesOuvertes: 'toutes',
    recherche: 'entete',
    notifications: undefined,
    etiquette: undefined,
    hrefAccueil: '/',
    libellePlus: undefined,
    plusOuvert: false,
    plusActif: false,
    plusControle: undefined,
    libelleEvitement: 'Aller au contenu',
    libelles: undefined,
  },
);
defineEmits<{ application: [id: string]; actionFlottante: [declencheur: HTMLElement]; rechercher: [declencheur: HTMLElement]; plus: [reste: EntreeNav[]]; notifications: [declencheur: HTMLElement] }>();

/** Props de l'indicateur de notifications, communes à l'en-tête d'ordinateur et à l'en-tête mobile. */
const indicateur = computed(() => ({
  nombre: props.notifications?.nombre,
  critique: props.notifications?.critique,
  href: props.notifications?.href,
  libelle: props.libelles?.notifications,
  libelleNombre: props.libelles?.nombreNotifications,
}));

/** Libellé du déclencheur d'en-tête : celui du menu, à défaut celui de la loupe mobile. */
const libelleRecherche = computed(() =>
  props.libelles?.menu?.rechercher ?? props.libelles?.rechercher ?? 'Rechercher ou lancer…',
);
</script>

<template>
  <div class="rk-coque">
    <LienEvitement :libelle="libelleEvitement" />
    <MenuLateral
      :applications="applications"
      :libelle-applications="libelles?.applications"
      :libelle-application-indisponible="libelles?.applicationIndisponible" @application="$emit('application', $event)"
      :produit="produit"
      :entrees="entrees"
      :rubriques="rubriques"
      :replie="replie"
      :rubriques-repliables="rubriquesRepliables"
      :rubriques-ouvertes="rubriquesOuvertes"
      :etiquette="etiquette"
      :href-accueil="hrefAccueil"
      :libelles="libelles?.menu"
      :sans-recherche="recherche !== 'menu'"
      @rechercher="(el) => $emit('rechercher', el)"
    >
      <template #espace="p"><slot name="espace" v-bind="p" /></template>
      <template v-if="recherche === 'menu' && $slots.recherche" #recherche="p"><slot name="recherche" v-bind="p" /></template>
      <template #pied="p"><slot name="pied-menu" v-bind="p" /></template>
    </MenuLateral>
    <div class="rk-coque-colonne">
      <EnTete :fil="fil" :libelle-fil-ariane="libelles?.filAriane" :titre="titre" :rubrique="rubrique" :icone="icone" :sous-titre="sousTitre">
        <template v-if="recherche === 'entete'" #recherche>
          <slot name="recherche" :replie="replie">
            <BoutonRecherche :libelle="libelleRecherche" @rechercher="(el) => $emit('rechercher', el)" />
          </slot>
        </template>
        <template #actions>
          <span id="actions-page" class="rk-contents" />
          <slot name="actions" />
        </template>
        <template v-if="$slots['contenu-notifications'] || notifications" #notifications>
          <slot v-if="$slots['contenu-notifications']" name="contenu-notifications" />
          <IndicateurNotifications v-else v-bind="indicateur" @ouvrir="(el) => $emit('notifications', el)" />
        </template>
        <template v-if="$slots['panneau-bascule']" #panneau-bascule><slot name="panneau-bascule" /></template>
        <template v-if="$slots.compte" #compte><slot name="compte" /></template>
      </EnTete>
      <EnTeteMobile :fil="fil" :libelle-fil-ariane="libelles?.filAriane" :titre="titre" :rubrique="rubrique" :produit="produit" :href-accueil="hrefAccueil" :libelle-accueil="libelles?.accueil" :libelle-rechercher="libelles?.rechercher" @rechercher="(el) => $emit('rechercher', el)">
        <template #actions><slot name="actions" /></template>
        <template v-if="$slots['recherche-mobile']" #recherche><slot name="recherche-mobile" /></template>
        <template v-if="$slots['contenu-notifications'] || notifications" #notifications>
          <slot v-if="$slots['contenu-notifications']" name="contenu-notifications" />
          <IndicateurNotifications v-else v-bind="indicateur" @ouvrir="(el) => $emit('notifications', el)" />
        </template>
        <template v-if="$slots['panneau-bascule']" #panneau-bascule><slot name="panneau-bascule" /></template>
        <template #photo><slot name="photo" /></template>
      </EnTeteMobile>
      <main id="contenu" class="rk-contenu"><slot /></main>
    </div>
    <slot name="panneau" />
    <BarreOnglets
      :action-flottante="actionFlottante" @action-flottante="$emit('actionFlottante', $event)"
      :entrees="entrees"
      :libelle-plus="libellePlus"
      :libelle-navigation="libelles?.navigation"
      :plus-ouvert="plusOuvert"
      :plus-actif="plusActif"
      :plus-controle="plusControle"
      @plus="(reste) => $emit('plus', reste)"
    />
  </div>
</template>
