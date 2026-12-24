import { createElement, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import {
  bornesEtiquette, geometrie, couleur, textesGraphique, type Forme, type GraphProps, type Genre,
} from '../graphiques/svg';
import { classeGraphique, legende, resume, total, valeurJauge } from '../graphiques/presentation';
import { ancreDateFlux, descriptionDate, estVide, indexClavier, placementInfobulle } from '../graphiques/interaction';

function attributsSvg(forme: Forme, identifiant: string) {
  const attributs = Object.fromEntries(Object.entries(forme.attrs).map(([nom, valeur]) => [
    nom.startsWith('data-') ? nom : nom.replace(/-([a-z])/g, (_, lettre: string) => lettre.toUpperCase()), valeur,
  ]));
  if (forme.degrade !== undefined) attributs.fill = `url(#${identifiant}-${forme.degrade})`;
  return attributs;
}

export function GraphSvg({ genre, graphique, centre }: {
  genre: Genre; graphique: GraphProps; centre?: ReactNode;
}) {
  const conteneur = useRef<HTMLDivElement>(null);
  const [largeur, changerLargeur] = useState(300);
  const [actif, changerActif] = useState<number | null>(null);
  const [dateActive, changerDateActive] = useState(0);
  const identifiant = useId();
  const dessin = geometrie(genre, graphique, largeur);
  const textes = textesGraphique(graphique.textes);
  const vide = estVide(graphique);
  const legendes = legende(genre, graphique);
  const estFlux = genre === 'flux';
  const estSparkline = genre === 'sparkline';
  const infobulle = actif === null ? '' : actif < dessin.formes.length
    ? dessin.formes[actif]?.texte ?? ''
    : descriptionDate(graphique, actif - dessin.formes.length);
  const ancreActive = actif === null || !infobulle ? undefined
    : actif < dessin.formes.length
      ? dessin.formes[actif]?.ancre
      : ancreDateFlux(dessin, actif - dessin.formes.length, graphique.donnees.length);
  const placement = ancreActive ? placementInfobulle(ancreActive, dessin.w, dessin.h) : undefined;

  useEffect(() => {
    const fermer = (event: KeyboardEvent) => {
      if (event.key === 'Escape') changerActif(null);
    };
    document.addEventListener('keydown', fermer);
    return () => document.removeEventListener('keydown', fermer);
  }, []);
  useEffect(() => {
    if (!conteneur.current || typeof ResizeObserver === 'undefined') return;
    const observateur = new ResizeObserver(entrees => {
      const mesure = entrees[0]?.contentRect.width;
      if (mesure) changerLargeur(mesure);
    });
    observateur.observe(conteneur.current);
    return () => observateur.disconnect();
  }, [vide]);

  function parcourir(event: React.KeyboardEvent, index: number) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    event.preventDefault();
    const prochain = indexClavier(event.key, index, graphique.donnees.length);
    changerDateActive(prochain);
    conteneur.current?.querySelector<SVGElement>(`[data-flux-index="${prochain}"]`)?.focus();
  }
  function annonce(texte: string) {
    return { 'aria-label': texte };
  }

  const styleFigure = dessin.margeGauche
    ? { '--rk-graph-marge-y': `${dessin.margeGauche}px` } as React.CSSProperties
    : undefined;

  return (
    <figure className={classeGraphique(genre)} style={styleFigure}>
      {vide ? <p role="status">{textes.aucuneDonnee}</p> : <>
        <div ref={conteneur} className="rk-graph-dessin">
          <svg viewBox={`0 0 ${dessin.w} ${dessin.h}`} height={dessin.h}
            role={estSparkline ? 'img' : 'group'} aria-label={resume(graphique, genre)}>
            <defs>
              {graphique.series.map((serie, index) => <linearGradient id={`${identifiant}-${index}`} key={serie.cle} x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stopColor={couleur(serie, index)} stopOpacity=".32" />
                <stop offset="1" stopColor={couleur(serie, index)} stopOpacity="0" />
              </linearGradient>)}
            </defs>
            {dessin.formes.map((forme, index) => createElement(forme.tag, {
              ...attributsSvg(forme, identifiant), key: index,
              tabIndex: forme.texte && !estFlux && !estSparkline ? 0 : undefined,
              className: forme.texte ? 'rk-graph-point' : 'rk-graph-decoration',
              role: forme.texte && !estSparkline ? 'img' : undefined,
              'aria-hidden': forme.texte && !estSparkline ? undefined : true,
              ...(forme.texte ? {
                ...(!estSparkline ? annonce(forme.texte) : {}),
                onMouseEnter: () => changerActif(index), onMouseLeave: () => changerActif(null),
                ...(!estSparkline ? {
                  onFocus: () => changerActif(index), onBlur: () => changerActif(null),
                } : {}),
              } : {}),
            }))}
            {estFlux && graphique.donnees.map((_, index) => {
              const indexActif = dessin.formes.length + index;
              return <g key={index} data-flux-index={index} role="group"
                tabIndex={dateActive % graphique.donnees.length === index ? 0 : -1}
                {...annonce(descriptionDate(graphique, index))}
                onFocus={() => { changerDateActive(index); changerActif(indexActif); }}
                onBlur={() => changerActif(null)} onKeyDown={event => parcourir(event, index)}>
                <rect x={index * dessin.w / graphique.donnees.length} y={0}
                  width={dessin.w / graphique.donnees.length} height={dessin.h} fill="none" pointerEvents="none" />
              </g>;
            })}
          </svg>
          {dessin.etiquettes.map((etiquette, index) => <span key={index} aria-hidden="true"
            className={`rk-graph-etiquette rk-graph-etiquette-${etiquette.alignement ?? 'centre'} ${etiquette.classe ? `rk-graph-${etiquette.classe}` : ''}`}
            style={{ left: `${etiquette.x / dessin.w * 100}%`, top: etiquette.y, ...bornesEtiquette(etiquette) }}>
            {etiquette.couleur && <i className="rk-graph-repere" style={{ '--serie': etiquette.couleur } as React.CSSProperties} />}
            {etiquette.texte}
          </span>)}
          {genre === 'beignet' && <div className="rk-graph-total" aria-hidden="true"><strong>{total(graphique)}</strong><small>{graphique.libelleTotal ?? 'alertes'}</small></div>}
          {genre === 'jauge' && <div className="rk-graph-centre" aria-hidden={centre !== undefined ? undefined : true}>
            {centre !== undefined ? centre : (graphique.texteCentre ?? valeurJauge(graphique))}
          </div>}
          {infobulle && <div className="rk-graph-tip" role="tooltip"
            data-position={placement?.position} style={placement?.style as React.CSSProperties}>{infobulle}</div>}
        </div>
        {legendes.length > 0 && <ul className="rk-graph-legende" aria-label={textes.legende}>
          {legendes.map((entree, index) => <li key={index}>
            <i className="rk-graph-repere" style={{ '--serie': entree.couleur } as React.CSSProperties} aria-hidden="true" />
            <span>{entree.nom}</span>{entree.valeur && <span className="rk-graph-legende-valeur">{entree.valeur}</span>}
          </li>)}
        </ul>}
      </>}
    </figure>
  );
}
