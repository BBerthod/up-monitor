import type { NomIcone } from '../../theme/src/vue'

// Icons chosen from data (a free string): a typed table to the design system
// catalogue, with a fallback for a value the table does not know.

const CHANNEL_ICONES: Readonly<Record<string, NomIcone>> = {
    email: 'courriel',
    slack: 'diese',
    discord: 'bulle',
    webhook: 'lien',
    telegram: 'avion',
    push: 'cloche',
}

const CAUSE_ICONES: Readonly<Record<string, NomIcone>> = {
    timeout: 'horloge',
    status_code: 'alerte',
    ssl: 'cadenas',
    keyword: 'message',
    error: 'erreur',
}

const pick = (table: Readonly<Record<string, NomIcone>>, key: string | null | undefined, fallback: NomIcone): NomIcone =>
    key != null && Object.hasOwn(table, key) ? table[key] : fallback

/** Icon of a notification channel type; an unknown type gets the webhook link. */
export const channelIcone = (type: string | null | undefined): NomIcone => pick(CHANNEL_ICONES, type, 'lien')

/** Icon of an incident cause; an unknown cause gets the generic exclamation. */
export const causeIcone = (cause: string | null | undefined): NomIcone => pick(CAUSE_ICONES, cause, 'exclamation')
