<script setup lang="ts">
import { computed, type Component } from 'vue';
import BarreOnglets from './BarreOnglets.vue';
import BoutonRecherche from './BoutonRecherche.vue';
import EnTete from './EnTete.vue';
import EnTeteMobile from './EnTeteMobile.vue';
import Halos from './Halos.vue';
import IndicateurNotifications from './IndicateurNotifications.vue';
import LienEvitement from './LienEvitement.vue';
import MenuLateral from './MenuLateral.vue';
import ReliefTopo from './ReliefTopo.vue';
import type { EntreeNav, LibellesCoque, NotificationsCoque, PositionRecherche, ProduitRadiank } from './types';

/**
 * Coque d'une page applicative (voir `docs/pages.md`) : relief au fond (halos en option, prop `halos`), menu latéral (1024 px et plus), en-tête de page,
 * en-tête compact et barre d'onglets (en dessous), puis le contenu dans `<main id="contenu">`.
 * La zone `#actions-page` de l'en-tête accueille les `ActionsPage` de la page ; le slot `actions` ajoute des actions à côté (en-têtes d'ordinateur et mobile).
 * La barre d'onglets garde ses quatre premières entrées ; `plus` part avec le reste, l'application ouvre son menu.
 * `recherche` place le déclencheur ⌘K : au centre de l'en-tête d'ordinateur (défaut), dans le menu latéral (`'menu'`) ou nulle part (`'aucune'`) ;
 * le slot `recherche` le remplace dans les deux positions. L'en-tête mobile garde sa loupe.
 * `notifications` (absent, rien) rend l'indicateur de notifications en dernier à droite de l'en-tête d'ordinateur et dans l'en-tête mobile, après la loupe ;
 * l'événement `notifications` part du bouton quand `href` est absent.
 */
const props = withDefaults(
  defineProps<{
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
    /** Fond : nombre de particules du relief (20 Ecryn, 10 Up) et multiplicateur de sa dérive. Le relief de la coque est en mode `trace` : ces deux props y sont sans effet. */
    particules?: number | undefined;
    amplitude?: number | undefined;
    /** Rétablit les halos derrière le relief (`Halos`). Absent, le fond est uni : relief seul. */
    halos?: boolean | undefined;
  }>(),
  {
    rubrique: undefined,
    icone: undefined,
    sousTitre: undefined,
    rubriques: undefined,
    replie: false,
    rubriquesRepliables: true,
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
    particules: 20,
    amplitude: 1,
    halos: false,
  },
);
defineEmits<{ rechercher: [declencheur: HTMLElement]; plus: [reste: EntreeNav[]]; notifications: [declencheur: HTMLElement] }>();

/** Props de l'indicateur de notifications, communes à l'en-tête d'ordinateur et à l'en-tête mobile. */
const indicateur = computed(() => ({
  nombre: props.notifications?.nombre,
  critique: props.notifications?.critique,
  href: props.notifications?.href,
  libelle: props.libelles?.notifications,
  libelleNombre: props.libelles?.nombreNotifications,
}));

/** Libellé du déclencheur d'en-tête : celui du menu, à défaut celui de la loupe mobile. */
const libelleRecherche = computed(() => props.libelles?.menu?.rechercher ?? props.libelles?.rechercher ?? 'Rechercher');
</script>

<template>
  <div class="rk-coque">
    <div class="rk-fond" aria-hidden="true">
      <Halos v-if="halos" />
      <ReliefTopo :particules="particules" :amplitude="amplitude" />
    </div>
    <LienEvitement :libelle="libelleEvitement" />
    <MenuLateral
      :produit="produit"
      :entrees="entrees"
      :rubriques="rubriques"
      :replie="replie"
      :rubriques-repliables="rubriquesRepliables"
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
      <EnTete :titre="titre" :rubrique="rubrique" :icone="icone" :sous-titre="sousTitre">
        <template v-if="recherche === 'entete'" #centre>
          <slot name="recherche" :replie="replie">
            <BoutonRecherche :libelle="libelleRecherche" @rechercher="(el) => $emit('rechercher', el)" />
          </slot>
        </template>
        <template #actions>
          <span id="actions-page" class="rk-contents" />
          <slot name="actions" />
          <IndicateurNotifications v-if="notifications" v-bind="indicateur" @ouvrir="(el) => $emit('notifications', el)" />
        </template>
      </EnTete>
      <EnTeteMobile :titre="titre" :rubrique="rubrique" :produit="produit" :href-accueil="hrefAccueil" :libelle-accueil="libelles?.accueil" :libelle-rechercher="libelles?.rechercher" @rechercher="(el) => $emit('rechercher', el)">
        <template #actions><slot name="actions" /></template>
        <template v-if="notifications" #notifications>
          <IndicateurNotifications v-bind="indicateur" @ouvrir="(el) => $emit('notifications', el)" />
        </template>
        <template #photo><slot name="photo" /></template>
      </EnTeteMobile>
      <main id="contenu" class="rk-contenu"><slot /></main>
    </div>
    <BarreOnglets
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
