/**
 * Worker du relief vivant : reçoit l'`OffscreenCanvas` transféré par `relief-vivant-pilote.ts` et y dessine hors du fil principal,
 * huit images par seconde par minuterie. Messages : `demarrer`, `pause`, `reprendre`, `redimensionner`, `couleur`, `arreter` (voir `MessageRelief`).
 * Si la toile ne donne pas de contexte 2D, il répond `{ type: 'echec' }` et le composant revient à l'image fixe.
 * Créé par `new Worker(new URL('./relief-vivant.worker.ts', import.meta.url), { type: 'module' })`, que Vite résout dans les applications.
 */
import { creerRecepteurRelief, type EchecRelief, type MessageRelief } from './relief-vivant';

const echec: EchecRelief = { type: 'echec' };
const recevoir = creerRecepteurRelief(() => self.postMessage(echec));
self.addEventListener('message', (evenement: MessageEvent<MessageRelief>) => recevoir(evenement.data));
