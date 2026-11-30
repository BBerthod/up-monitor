import { useEffect, useId, useMemo, useRef, useState, type CSSProperties } from 'react';
import { EPAISSEUR_ACCENT, EPAISSEUR_FINE } from '../charte/relief-isolignes';
import { TRACES_ISOLIGNES } from '../charte/relief-isolignes-traces';
import { piloterDerive, type ModeRelief } from '../charte/relief-mode';
import { lancerTrace } from '../charte/relief-trace';

const POINTS: readonly (readonly [number, number])[] = [
  [120, 160], [310, 720], [460, 320], [610, 880], [720, 160],
  [850, 620], [980, 400], [1120, 840], [1240, 200], [1360, 700],
  [60, 520], [220, 900], [390, 60], [540, 600], [680, 460],
  [790, 940], [920, 80], [1060, 560], [1190, 460], [1400, 940],
];

/** Les niveaux sont pré-générés (`scripts/generer-relief.ts`) : partagés par toutes les instances. */
const NIVEAUX = TRACES_ISOLIGNES.map((t, i) => ({ ...t, i }));
const FINS = NIVEAUX.filter((n) => !n.accent);
const ACCENTS = NIVEAUX.filter((n) => n.accent);

export interface ReliefTopoProps {
  /** Nombre de points (0 à 20, 20 par défaut). Sans effet en mode `trace` : il n'y a pas de particules. */
  particules?: number | undefined;
  /** Multiplicateur de la dérive : 1 = valeur d'Ecryn, 0,5 = plus discret (Up). Passe par `--relief-amplitude` (voir `composants.css`). Sans effet en mode `trace`. */
  amplitude?: number | undefined;
  /**
   * `'trace'` (défaut) : les courbes se dessinent une fois à l'arrivée de la page (une seule fois par chargement : les montages suivants
   * affichent directement le relief fixe), puis plus rien ne bouge ; ni particules ni dérive.
   * `'calme'` : la dérive tourne 10 s après le montage puis se met en pause (`.rk-en-pause`), reprend 10 s quand la fenêtre retrouve le focus
   * et s'arrête à sa perte. `'continu'` : dérive sans fin (comportement de la 0.7.3). `'fixe'` : n'anime jamais.
   * `'calme'` et `'continu'` sont déconseillés derrière des cartes en verre (`backdrop-filter`) : la dérive les fait scintiller.
   */
  mode?: ModeRelief | undefined;
}

/**
 * Courbes de niveau et particules du fond : isolignes plein cadre, un tracé par niveau défini une fois (`<defs>`) puis rendu par un `<use>`,
 * fin et gris (`.relief-fines`) ou accentué, plus épais, dans la couleur du relief (`.relief-accents`). Intensités par jetons (`relief.css`).
 * L'animation se met aussi en pause quand l'onglet est masqué et disparaît sous `prefers-reduced-motion`.
 */
export function ReliefTopo({ particules = 20, amplitude = 1, mode = 'trace' }: ReliefTopoProps) {
  const uid = useId().replaceAll(':', '');
  const racine = useRef<HTMLDivElement>(null);
  // Pause du mode calme, fixe ou trace (`.rk-en-pause`) ; elle s'ajoute à celle de l'onglet masqué (`.relief-pause`).
  const [enPause, setEnPause] = useState(mode === 'fixe' || mode === 'trace');
  useEffect(() => piloterDerive(mode, setEnPause), [mode]);
  // Le nettoyage annule le tracé en cours (démontage ou changement de mode).
  useEffect(() => (mode === 'trace' ? lancerTrace(racine.current?.querySelector('.relief-courbes') ?? null) : undefined), [mode]);
  const [pause, setPause] = useState(() => typeof document !== 'undefined' && document.hidden);
  useEffect(() => {
    const surVisibilite = (): void => setPause(document.hidden);
    surVisibilite();
    document.addEventListener('visibilitychange', surVisibilite);
    return () => document.removeEventListener('visibilitychange', surVisibilite);
  }, []);
  // Un nombre borné inchangé (par exemple 20 puis 99) ne recalcule pas la liste des points.
  const nombre = Math.max(0, Math.min(POINTS.length, Math.floor(particules)));
  // Ni la pause ni l'amplitude ne changent les SVG : leurs éléments sont mémorisés et React saute ces sous-arbres.
  const courbes = useMemo(() => (
    <svg className="relief-ondulation relief-courbes" viewBox="0 0 1440 1000" preserveAspectRatio="none" focusable="false">
      <g className="relief-lignes" fill="none" strokeLinejoin="round" strokeLinecap="round">
        <defs>
          <linearGradient id={`relief-${uid}-accent`} gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="1440" y2="1000">
            <stop offset="0" className="relief-accent-plein" />
            <stop offset="0.35" className="relief-accent-sombre" />
            <stop offset="0.65" className="relief-accent-plein" />
            <stop offset="1" className="relief-accent-sombre" />
          </linearGradient>
          {NIVEAUX.map(({ d, i }) => (
            <path key={i} id={`relief-${uid}-${String(i)}`} d={d} vectorEffect="non-scaling-stroke" />
          ))}
        </defs>
        <g className="relief-fines" stroke="var(--relief-trait-fin)" strokeWidth={EPAISSEUR_FINE}>
          {FINS.map(({ i }) => (
            <use key={i} href={`#relief-${uid}-${String(i)}`} className="relief-niveau" />
          ))}
        </g>
        <g className="relief-accents" stroke={`url(#relief-${uid}-accent)`} strokeWidth={EPAISSEUR_ACCENT}>
          {ACCENTS.map(({ i }) => (
            <use key={i} href={`#relief-${uid}-${String(i)}`} className="relief-niveau relief-niveau-accent" />
          ))}
        </g>
      </g>
    </svg>
  ), [uid]);
  const nuage = useMemo(() => (
    <svg className="relief-ondulation relief-couche-particules" viewBox="0 0 1440 1000" preserveAspectRatio="none" focusable="false">
      <g className="relief-particules" fill="var(--trait-relief)">
        {POINTS.slice(0, nombre).map(([x, y], i) => (
          <circle key={i} className="relief-particule" cx={x} cy={y} r="2.6" style={{ animationDuration: `${String(14 + (i % 5) * 2)}s`, animationDelay: `${String(-i * 3.1)}s` }} />
        ))}
      </g>
    </svg>
  ), [nombre]);
  return (
    <div ref={racine} aria-hidden="true" data-relief className={['relief-topo rk-relief', mode === 'trace' && 'relief-mode-trace', pause && 'relief-pause', enPause && 'rk-en-pause'].filter(Boolean).join(' ')} style={{ '--relief-amplitude': amplitude } as CSSProperties}>
      {courbes}
      {mode !== 'trace' && nuage}
    </div>
  );
}
