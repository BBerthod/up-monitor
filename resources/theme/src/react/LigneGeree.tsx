import { useRef, useState, type ReactNode } from 'react';
import { MenuActions } from './MenuActions';
import { Bouton } from './Bouton';

export interface LigneGereeProps {
  titre: string;
  meta?: string | undefined;
  prefixe?: ReactNode;
  action?: ReactNode;
  /** Entrées, groupes et sous-vues de `MenuActions`. */
  menu?: ReactNode;
  /** Nom accessible du bouton et du menu d'actions (« Plus d'actions » par défaut). */
  libellePlusActions?: string | undefined;
}

/** Ligne d'une `ListeGeree` : identité, texte secondaire et actions propres à la ligne. */
export function LigneGeree({ titre, meta, prefixe, action, menu, libellePlusActions = 'Plus d\'actions' }: LigneGereeProps) {
  const ancre = useRef<HTMLSpanElement>(null);
  const [ouvert, setOuvert] = useState(false);
  const avecMenu = menu !== undefined && menu !== null && menu !== false;
  return (
    <li className="rk-ligne-geree">
      {prefixe != null && <div className="rk-ligne-geree-prefixe">{prefixe}</div>}
      <div className="rk-ligne-geree-texte"><span className="rk-ligne-geree-titre">{titre}</span>{meta && <p className="rk-ligne-geree-meta">{meta}</p>}</div>
      {(action != null || avecMenu) && <div className="rk-ligne-geree-actions">
        {action != null && <div className="rk-ligne-geree-action">{action}</div>}
        {avecMenu && <span ref={ancre} className="rk-ligne-geree-menu"><Bouton variante="discret" aria-label={libellePlusActions} aria-haspopup="menu" aria-expanded={ouvert} onClick={() => setOuvert((v) => !v)}>…</Bouton></span>}
      </div>}
      {avecMenu && <MenuActions ouvert={ouvert} ancre={ancre.current?.querySelector('button') ?? null} libelle={libellePlusActions} onFermer={() => setOuvert(false)}>{menu}</MenuActions>}
    </li>
  );
}
