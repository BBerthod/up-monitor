<script setup lang="ts">
import { computed, ref, useAttrs, useId } from 'vue';
defineOptions({ inheritAttrs: false });
/**
 * Champ de mot de passe : le balisage et les classes de `ChampTexte`, plus un bouton afficher/masquer (`aria-pressed`) dans le champ.
 * `autocomplete` va sur la saisie (`current-password` pour une connexion, `new-password` pour une création ou une réinitialisation).
 */
const props = withDefaults(defineProps<{
  libelle: string;
  aide?: string | undefined;
  erreur?: string | undefined;
  facultatif?: boolean | undefined;
  /** Texte du repère `facultatif`. */
  libelleFacultatif?: string | undefined;
  desactive?: boolean | undefined;
  /** Nom accessible du bouton, fixe : `aria-pressed` porte l'état. */
  libelleAfficher?: string;
  /** Texte visible quand le mot de passe est masqué. */
  texteAfficher?: string;
  /** Texte visible quand le mot de passe est lisible. */
  texteMasquer?: string;
}>(), { libelleFacultatif: '(facultatif)', libelleAfficher: 'Afficher le mot de passe', texteAfficher: 'Afficher', texteMasquer: 'Masquer' });
const valeur = defineModel<string>({ default: '' });
const attrs = useAttrs();
const genere = `champ-${useId()}`;
const id = computed(() => String(attrs.id ?? genere));
const visible = ref(false);
const description = computed(() => [attrs['aria-describedby'], props.aide && `${id.value}-aide`, props.erreur && `${id.value}-erreur`].filter(Boolean).join(' ') || undefined);
</script>
<template>
  <div class="rk-champ">
    <label :for="id" class="rk-champ-libelle">{{ libelle }} <span v-if="facultatif" class="rk-champ-facultatif">{{ libelleFacultatif }}</span></label>
    <div class="rk-saisie-groupe rk-mot-de-passe">
      <input autocapitalize="off" spellcheck="false" v-bind="$attrs" :id="id" :type="visible ? 'text' : 'password'" :value="valeur" class="rk-saisie" :disabled="desactive" :aria-describedby="description" :aria-invalid="erreur ? true : undefined" @input="valeur = ($event.target as HTMLInputElement).value" />
      <button type="button" class="rk-mot-de-passe-bascule" :aria-label="libelleAfficher" :aria-pressed="visible" :aria-controls="id" :disabled="desactive" @click="visible = !visible"><span aria-hidden="true">{{ visible ? texteMasquer : texteAfficher }}</span></button>
    </div>
    <p v-if="aide" :id="`${id}-aide`" class="rk-champ-aide">{{ aide }}</p>
    <p v-if="erreur" :id="`${id}-erreur`" class="rk-champ-erreur" role="alert">{{ erreur }}</p>
  </div>
</template>
