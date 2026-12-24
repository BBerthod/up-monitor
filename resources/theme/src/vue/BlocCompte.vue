<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import LienRadiank from './LienRadiank.vue';
import PhotoProfil from './PhotoProfil.vue';
import Pictogramme from './Pictogramme.vue';
import type { ChoixTheme } from './theme';
import type { ActionCompte, LibellesBlocCompte } from './types';

/** Déclencheur compact et menu du compte ; le thème reste piloté par l'application. */
const props = withDefaults(defineProps<{
  nom: string;
  secondaire?: string | undefined;
  /** @deprecated Utiliser `secondaire`. */
  role?: string | undefined;
  photo?: string | null | undefined;
  initiales?: string | undefined;
  enLigne?: boolean | undefined;
  hrefCompte: string;
  theme?: ChoixTheme | undefined;
  replie?: boolean | undefined;
  tactile?: boolean | undefined;
  actions?: readonly ActionCompte[] | undefined;
  ouvert?: boolean | undefined;
  /** Pictogramme de la ligne « Mon compte », et d'elle seule : `reglages` quand l'application la renomme « Réglages ». */
  pictogrammeCompte?: string | undefined;
  libelles?: Partial<LibellesBlocCompte> | undefined;
}>(), { pictogrammeCompte: 'utilisateur', photo: null, enLigne: false, replie: false, tactile: false, ouvert: undefined, actions: () => [] });
const emit = defineEmits<{ deconnexion: []; action: [cle: string]; 'update:theme': [choix: ChoixTheme]; 'update:ouvert': [ouvert: boolean] }>();
const interne = ref(false);
const estOuvert = computed(() => props.ouvert ?? interne.value);
const declencheur = ref<HTMLButtonElement | null>(null);
const menu = ref<HTMLDivElement | null>(null);
const id = `compte-${useId()}`;
const ligne = computed(() => props.secondaire ?? props.role);
const choixThemes: ChoixTheme[] = ['clair', 'sombre', 'systeme'];
const textes = computed<LibellesBlocCompte>(() => ({ compte: 'Compte', ouvrir: 'Ouvrir le menu du compte', apparence: 'Apparence', clair: 'Clair', sombre: 'Sombre', systeme: 'Système', monCompte: 'Mon compte', deconnexion: 'Déconnexion', ...props.libelles }));
function definir(valeur: boolean): void {
  if (props.ouvert === undefined) interne.value = valeur;
  emit('update:ouvert', valeur);
}
function fermer(rendreFocus = false): void {
  definir(false);
  if (rendreFocus) declencheur.value?.focus();
}
function entrees(): HTMLElement[] {
  return [...(menu.value?.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"]') ?? [])];
}
function ouvrirAuClavier(e: KeyboardEvent): void {
  if (!['Enter', ' ', 'ArrowDown'].includes(e.key)) return;
  e.preventDefault();
  definir(true);
  if (estOuvert.value) void nextTick(() => entrees()[0]?.focus());
}
function naviguer(e: KeyboardEvent): void {
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) return;
  e.preventDefault();
  const liste = entrees();
  const i = liste.indexOf(document.activeElement as HTMLElement);
  const suivant = e.key === 'Home' ? 0 : e.key === 'End' ? liste.length - 1 : (i + (e.key === 'ArrowDown' ? 1 : -1) + liste.length) % liste.length;
  liste[suivant]?.focus();
}
function touche(e: KeyboardEvent): void {
  if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); fermer(true); }
  if (e.key === 'Tab') fermer(true);
}
function dehors(e: MouseEvent): void {
  if (!menu.value?.contains(e.target as Node) && !declencheur.value?.contains(e.target as Node)) fermer();
}
watch(menu, (element) => { if (element) entrees()[0]?.focus(); }, { flush: 'post' });
watch(estOuvert, (ouvert, _, nettoyer) => {
  if (!ouvert) return;
  document.addEventListener('keydown', touche);
  document.addEventListener('mousedown', dehors);
  nettoyer(() => {
    document.removeEventListener('keydown', touche);
    document.removeEventListener('mousedown', dehors);
  });
}, { immediate: true });
function activer(cle: string): void { emit('action', cle); fermer(true); }
function deconnecter(): void { emit('deconnexion'); fermer(true); }
</script>

<template>
  <section class="bloc-compte" :class="{ 'compte-replie': replie }" :aria-label="textes.compte">
    <button ref="declencheur" type="button" class="compte-declencheur" :class="{ 'rk-compte-replie': replie }" :title="nom" :aria-label="replie ? `${nom}, ${textes.ouvrir}` : undefined" aria-haspopup="menu" :aria-expanded="estOuvert" :aria-controls="id" @click="definir(!estOuvert)" @keydown="ouvrirAuClavier">
      <PhotoProfil :src="photo" :nom="nom" :initiales="initiales" :en-ligne="enLigne" :taille="28" />
      <template v-if="!replie">
        <span class="compte-identite"><span class="compte-nom">{{ nom }}</span><span v-if="ligne" class="compte-role">{{ ligne }}</span></span>
        <svg class="rk-icone compte-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m8 9 4-4 4 4m-8 6 4 4 4-4" /></svg>
      </template>
    </button>
    <Teleport to="body" :disabled="!tactile">
      <template v-if="estOuvert">
        <div v-if="tactile" class="compte-voile" aria-hidden="true" @click="fermer()" />
        <div :id="id" ref="menu" role="menu" :aria-label="textes.compte" class="compte-menu" :class="{ 'compte-menu-cote': replie, 'compte-menu-tactile': tactile }" @keydown="naviguer">
          <div class="compte-identite compte-identite-complete" role="presentation"><span class="compte-nom">{{ nom }}</span><span v-if="ligne" class="compte-role">{{ ligne }}</span></div>
          <LienRadiank :href="hrefCompte" role="menuitem" :tabindex="-1" class="compte-ligne" @click="fermer(true)"><Pictogramme :nom="pictogrammeCompte" />{{ textes.monCompte }}</LienRadiank>
          <template v-for="a in actions" :key="a.cle">
            <LienRadiank v-if="a.href !== undefined" :href="a.href" role="menuitem" :tabindex="-1" class="compte-ligne" :class="{ 'compte-ligne-erreur': a.danger }" @click="fermer(true)"><component :is="a.icone" v-if="a.icone" class="rk-icone" aria-hidden="true" focusable="false" />{{ a.libelle }}</LienRadiank>
            <button v-else type="button" role="menuitem" :tabindex="-1" class="compte-ligne" :class="{ 'compte-ligne-erreur': a.danger }" @click="activer(a.cle)"><component :is="a.icone" v-if="a.icone" class="rk-icone" aria-hidden="true" focusable="false" />{{ a.libelle }}</button>
          </template>
          <div v-if="theme !== undefined" role="group" :aria-label="textes.apparence" class="compte-apparence"><span aria-hidden="true">{{ textes.apparence }}</span><div class="compte-segments"><button v-for="choix in choixThemes" :key="choix" type="button" role="menuitemradio" :aria-checked="theme === choix" :tabindex="-1" @click="emit('update:theme', choix)">{{ textes[choix] }}</button></div></div>
          <div role="separator" class="compte-filet" />
          <button type="button" role="menuitem" :tabindex="-1" class="compte-ligne compte-ligne-erreur" @click="deconnecter"><Pictogramme nom="sortie" />{{ textes.deconnexion }}</button>
        </div>
      </template>
    </Teleport>
  </section>
</template>
