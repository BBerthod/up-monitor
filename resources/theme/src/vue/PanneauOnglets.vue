<script setup lang="ts">
import {
  computed, nextTick, onActivated, onBeforeMount, onDeactivated, onMounted, onUnmounted, ref, useId, watch,
} from 'vue';
import {
  activerModalitePanneau, deplacerOnglet, libelleFermerPanneau, libellePanneau, ongletsParDefaut, suivreLargeurPanneau,
} from '../charte/panneau-onglets';
import Icone from './Icone.vue';

// Props locales, en phase avec PanneauOngletsProps (./types).
const props = withDefaults(defineProps<{
  id?: string | undefined;
  onglets?: readonly { id: string; libelle: string; compte?: number | undefined }[] | undefined;
  libelle?: string | undefined;
  libelleFermer?: string | undefined;
  retourFocus?: (() => HTMLElement | null | undefined) | undefined;
}>(), { onglets: () => ongletsParDefaut, libelle: libellePanneau, libelleFermer: libelleFermerPanneau });
const actif = defineModel<string>('actif', { required: true });
const ouvert = defineModel<boolean>('ouvert', { required: true });
defineSlots<{ [id: string]: () => unknown }>();

const base = `panneau-onglets-${useId()}`;
const courant = computed(() => props.onglets.find((o) => o.id === actif.value)?.id);
const focalisable = computed(() => courant.value ?? props.onglets[0]?.id);
const idOnglet = (cle: string) => `${base}-onglet-${encodeURIComponent(cle)}`;
const idPanneau = (cle: string) => `${base}-panneau-${encodeURIComponent(cle)}`;
const panneau = ref<HTMLElement | null>(null);
const etroit = ref(false);
const dansDocument = ref(false);
const modal = computed(() => ouvert.value && etroit.value);
let focusOuverture: Element | null = null;
let focusDansPanneau = false;
let fermetureDemandee = false;
let arreterLargeur: (() => void) | undefined;

onBeforeMount(() => {
  if (ouvert.value) focusOuverture = document.activeElement;
});
function demarrer(): void {
  if (arreterLargeur) return;
  arreterLargeur = suivreLargeurPanneau(panneau.value!, (valeur) => { etroit.value = valeur; });
  dansDocument.value = true;
}
function arreter(): void {
  arreterLargeur?.();
  arreterLargeur = undefined;
  dansDocument.value = false;
}
onMounted(demarrer);
onActivated(demarrer);
onDeactivated(arreter);
onUnmounted(arreter);
watch(() => dansDocument.value && modal.value, (valeur, _, nettoyer) => {
  if (valeur && panneau.value) nettoyer(activerModalitePanneau(panneau.value, fermer));
}, { flush: 'post' });

// Lire le focus avant que le navigateur ne le retire en appliquant hidden.
watch(ouvert, (valeur) => {
  const focus = panneau.value?.ownerDocument.activeElement ?? null;
  if (valeur) focusOuverture = focus;
  else focusDansPanneau = panneau.value?.contains(focus) ?? false;
});
watch(ouvert, (valeur) => {
  if (valeur) return;
  if (fermetureDemandee || focusDansPanneau) {
    const cible = props.retourFocus ? props.retourFocus() : focusOuverture;
    if (cible instanceof HTMLElement && cible.isConnected) cible.focus();
  }
  fermetureDemandee = false;
}, { flush: 'post' });

function fermer(): void {
  fermetureDemandee = true;
  ouvert.value = false;
  void nextTick(() => { fermetureDemandee = false; });
}

function choisir(cle: string): void {
  if (cle !== actif.value) actif.value = cle;
}

function clavier(e: KeyboardEvent): void {
  const cible = deplacerOnglet(e, e.currentTarget as HTMLElement);
  if (cible !== null) choisir(props.onglets[cible]!.id);
}

function echap(e: KeyboardEvent): void {
  if (!ouvert.value || modal.value || e.defaultPrevented || e.isComposing || e.key !== 'Escape') return;
  e.preventDefault();
  fermer();
}
</script>

<template>
  <section ref="panneau" :id="id ?? base" class="rk-panneau-onglets" :aria-label="libelle" :hidden="!ouvert"
    :role="modal ? 'dialog' : 'complementary'" :aria-modal="modal ? true : undefined" @keydown="echap">
    <div class="rk-panneau-onglets-interieur">
      <header class="rk-panneau-onglets-entete">
        <div role="tablist" class="rk-onglets-liste" :aria-label="libelle" @keydown="clavier">
          <button
            v-for="o in onglets"
            :id="idOnglet(o.id)"
            :key="o.id"
            type="button"
            role="tab"
            class="rk-onglet"
            :aria-selected="o.id === courant"
            :aria-controls="idPanneau(o.id)"
            :tabindex="o.id === focalisable ? 0 : -1"
            @click="choisir(o.id)"
          >
            {{ o.libelle }}<span v-if="o.compte !== undefined" class="rk-onglet-compte">{{ o.compte }}</span>
          </button>
        </div>
        <button type="button" class="rk-bouton-icone rk-panneau-onglets-fermer" :aria-label="libelleFermer"
          @click="fermer"><Icone nom="fermer" /></button>
      </header>
      <div
        v-for="o in onglets"
        :id="idPanneau(o.id)"
        :key="o.id"
        role="tabpanel"
        class="rk-panneau-onglets-corps"
        :aria-labelledby="idOnglet(o.id)"
        tabindex="0"
        :hidden="o.id !== courant"
      >
        <slot :name="o.id" />
      </div>
    </div>
  </section>
</template>
