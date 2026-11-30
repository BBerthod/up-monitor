import type { InjectionKey } from 'vue';

/** Posée par `CoqueHorsApplication` : le `h1` de la page est alors celui de la coque, `PageErreur` n'en rend pas un second. */
export const CLE_HORS_APPLICATION: InjectionKey<boolean> = Symbol('rk-hors-application');
