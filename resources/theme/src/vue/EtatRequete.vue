<script setup lang="ts" generic="T">
import { computed } from 'vue';
import { etatRequete, messageErreur } from '../charte/etat-requete';
import Alerte from './Alerte.vue';
import Bouton from './Bouton.vue';
import EtatVide from './EtatVide.vue';
import Squelette from './Squelette.vue';

/**
 * Affiche les états d'une requête : squelette pendant le chargement, `Alerte` danger avec « Réessayer » en erreur, `EtatVide` sans élément,
 * emplacement par défaut (reçoit `{ donnees }`) en succès. L'état se déduit de `chargement`, `erreur` et `donnees` par `etatRequete` : l'erreur prime ;
 * un chargement avec des données déjà là garde le contenu, pose `aria-busy` et un indicateur discret (pas de squelette). Sans donnée, sans erreur et
 * sans chargement, rien ne s'affiche. Le texte « Chargement… » passe par une zone `role="status"` hors de la zone `aria-busy`, annoncée à l'arrivée du
 * chargement seulement (pas à un rafraîchissement). Aucun focus n'est déplacé. Un écouteur `@reessayer` fait apparaître le bouton.
 * Emplacements : `chargement` (squelette sur mesure), `action-vide` (action de l'état vide).
 */
const props = withDefaults(
  defineProps<{
    chargement?: boolean | undefined;
    /** Message, `Error` ou autre valeur d'erreur ; une valeur fausse vaut « pas d'erreur ». */
    erreur?: unknown;
    donnees?: T | null | undefined;
    /** Remplace le critère par défaut (tableau, `Map` ou `Set` sans élément). */
    estVide?: ((donnees: T) => boolean) | undefined;
    /** Titre de l'état vide. */
    vide?: string | undefined;
    texteVide?: string | undefined;
    libelleChargement?: string | undefined;
    /** Forme du squelette par défaut : `lignes` (texte), `carte` ou `tableau`. */
    squelette?: 'lignes' | 'carte' | 'tableau' | undefined;
    lignesSquelette?: number | undefined;
    titreErreur?: string | undefined;
    libelleReessayer?: string | undefined;
    /** Déclaré comme prop pour savoir si l'application écoute `reessayer` : sans écouteur, pas de bouton. */
    onReessayer?: (() => void) | undefined;
  }>(),
  {
    chargement: false, donnees: undefined, estVide: undefined, vide: 'Aucune donnée', texteVide: undefined,
    libelleChargement: 'Chargement…', squelette: 'lignes', lignesSquelette: 3, titreErreur: 'Chargement impossible', libelleReessayer: 'Réessayer', onReessayer: undefined,
  },
);
defineSlots<{
  default?: (props: { donnees: NonNullable<T> }) => unknown;
  chargement?: () => unknown;
  'action-vide'?: () => unknown;
}>();

const resultat = computed(() => etatRequete<T>({ chargement: props.chargement, erreur: props.erreur, donnees: props.donnees, estVide: props.estVide }));
const etat = computed(() => resultat.value.etat);
const occupe = computed(() => etat.value === 'chargement' || resultat.value.rafraichissement);
const message = computed(() => messageErreur(props.erreur));
</script>

<template>
  <div class="rk-etat-requete">
    <div role="status" class="rk-sr">{{ etat === 'chargement' ? libelleChargement : '' }}</div>
    <div v-if="etat !== 'inactif'" class="rk-etat-requete-zone" :aria-busy="occupe || undefined">
      <template v-if="etat === 'chargement'">
        <slot name="chargement">
          <Squelette v-if="squelette === 'lignes'" forme="texte" :lignes="lignesSquelette" />
          <div v-else-if="squelette === 'carte'" class="carte rk-etat-requete-carte">
            <div class="rk-etat-requete-carte-entete"><Squelette forme="rond" :largeur="40" /><Squelette forme="texte" largeur="50%" /></div>
            <Squelette forme="texte" :lignes="3" />
          </div>
          <div v-else class="rk-etat-requete-tableau">
            <div v-for="n in lignesSquelette" :key="n" class="rk-etat-requete-tableau-ligne"><Squelette v-for="c in 4" :key="c" forme="texte" /></div>
          </div>
        </slot>
      </template>
      <Alerte v-else-if="etat === 'erreur'" ton="danger" :titre="titreErreur">
        {{ message }}
        <template v-if="onReessayer !== undefined" #actions><Bouton taille="petit" @click="onReessayer()">{{ libelleReessayer }}</Bouton></template>
      </Alerte>
      <EtatVide v-else-if="etat === 'vide'" :titre="vide" :texte="texteVide">
        <template v-if="$slots['action-vide']" #action><slot name="action-vide" /></template>
      </EtatVide>
      <slot v-else :donnees="(donnees as NonNullable<T>)" />
      <span v-if="resultat.rafraichissement" class="rk-squelette rk-etat-requete-indicateur" aria-hidden="true" />
    </div>
  </div>
</template>
