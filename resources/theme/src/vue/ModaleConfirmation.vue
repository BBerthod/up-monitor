<script setup lang="ts">
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue';
import Bouton from './Bouton.vue';
import ChampTexte from './ChampTexte.vue';
import Modale from './Modale.vue';

/**
 * Demande de confirmation sur une `Modale` de taille `petite` : un message, une saisie de confirmation facultative, « Annuler » et la confirmation.
 * `ouvert` est contrôlé (`v-model:ouvert`). `danger` : le bouton de confirmation est en variante `danger` et le focus initial va à « Annuler ».
 * `saisieAttendue` : le bouton de confirmation reste désactivé tant que la saisie diffère. `confirmer` est émis au clic sur la confirmation ;
 * la modale ne se ferme pas d'elle-même : le parent la ferme (`ouvert` à `false`) quand l'action est faite.
 */
const props = withDefaults(
  defineProps<{
    titre: string;
    message: string;
    libelleConfirmer: string;
    libelleAnnuler?: string | undefined;
    danger?: boolean | undefined;
    saisieAttendue?: string | undefined;
  }>(),
  { libelleAnnuler: 'Annuler', danger: false, saisieAttendue: undefined },
);
const emit = defineEmits<{ confirmer: [] }>();
const ouvert = defineModel<boolean>('ouvert', { default: false });

const saisie = ref('');
const idAnnuler = `modale-confirmation-annuler-${useId()}`;
const confirmationBloquee = computed(() => props.saisieAttendue !== undefined && saisie.value !== props.saisieAttendue);

// Focus initial sur « Annuler » quand l'action est destructive, une fois le showModal de `Modale` passé.
async function focuserAnnuler(): Promise<void> {
  await nextTick();
  if (ouvert.value && props.danger) document.getElementById(idAnnuler)?.focus();
}
// La saisie repart de zéro à chaque ouverture.
watch(ouvert, (v) => {
  if (v) void focuserAnnuler();
  else saisie.value = '';
});
onMounted(() => {
  if (ouvert.value) void focuserAnnuler();
});
</script>

<template>
  <Modale v-model:ouvert="ouvert" :titre="titre" taille="petite">
    <p>{{ message }}</p>
    <div v-if="saisieAttendue !== undefined" class="rk-modale-confirmation-saisie">
      <ChampTexte v-model="saisie" :libelle="`Saisissez « ${saisieAttendue} » pour confirmer`" autocomplete="off" />
    </div>
    <template #pied>
      <Bouton :id="idAnnuler" variante="secondaire" @click="ouvert = false">{{ libelleAnnuler }}</Bouton>
      <Bouton :variante="danger ? 'danger' : 'primaire'" :desactive="confirmationBloquee" @click="emit('confirmer')">{{ libelleConfirmer }}</Bouton>
    </template>
  </Modale>
</template>
