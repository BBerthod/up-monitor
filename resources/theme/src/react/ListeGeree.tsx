import { Children, Fragment, isValidElement, type ReactNode } from 'react';

export interface ListeGereeProps {
  vide?: ReactNode;
  children?: ReactNode;
}

function avecContenu(contenu: ReactNode): boolean {
  return Children.toArray(contenu).some((n) => isValidElement<{ children?: ReactNode }>(n) && n.type === Fragment ? avecContenu(n.props.children) : typeof n !== 'string' || n.trim() !== '');
}

/** Liste native de `LigneGeree` ; sans ligne, affiche le contenu `vide`. */
export function ListeGeree({ vide, children }: ListeGereeProps) {
  return avecContenu(children) ? <ul className="rk-liste-geree">{children}</ul> : <div className="rk-liste-geree-vide">{vide}</div>;
}
