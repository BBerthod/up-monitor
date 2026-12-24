import { Component, createRef, useId, type KeyboardEvent, type ReactNode } from 'react';
import {
  activerModalitePanneau, deplacerOnglet, libelleFermerPanneau, libellePanneau, ongletsParDefaut, suivreLargeurPanneau,
} from '../charte/panneau-onglets';
import { Icone } from './Icone';
import type { PanneauOngletsProps } from './types';

type CadrePanneauProps = Pick<PanneauOngletsProps, 'ouvert' | 'retourFocus'> & {
  id: string;
  libelle: string;
  onFermer: () => void;
  children: (fermer: () => void) => ReactNode;
};

class CadrePanneau extends Component<CadrePanneauProps, { etroit: boolean }> {
  state = { etroit: false };
  private panneau = createRef<HTMLElement>();
  private focusOuverture: Element | null = null;
  private fermetureDemandee = false;
  private arreterLargeur: (() => void) | undefined;
  private arreterModalite: (() => void) | undefined;

  private fermer = (): void => {
    this.fermetureDemandee = true;
    this.props.onFermer();
    // Traiter le refus même si le parent garde ses props et ne se met pas à jour.
    if (this.panneau.current && this.props.ouvert) this.forceUpdate();
  };

  componentDidMount(): void {
    const panneau = this.panneau.current!;
    const focus = panneau.ownerDocument.activeElement;
    if (this.props.ouvert && !panneau.contains(focus)) this.focusOuverture = focus;
    this.arreterLargeur = suivreLargeurPanneau(panneau, (etroit) => {
      this.setState((etat) => etat.etroit === etroit ? null : { etroit });
    });
    this.synchroniserModalite();
  }

  componentWillUnmount(): void {
    this.arreterLargeur?.();
    this.arreterLargeur = undefined;
    this.arreterModalite?.();
    this.arreterModalite = undefined;
  }

  // Lire le focus avant que le navigateur ne le retire en appliquant hidden.
  getSnapshotBeforeUpdate(precedent: CadrePanneauProps): boolean {
    const panneau = this.panneau.current!;
    const focus = panneau.ownerDocument.activeElement;
    if (!precedent.ouvert && this.props.ouvert) this.focusOuverture = focus;
    return precedent.ouvert && !this.props.ouvert && panneau.contains(focus);
  }

  private synchroniserModalite(): void {
    const modal = this.props.ouvert && this.state.etroit;
    if (modal === Boolean(this.arreterModalite)) return;
    this.arreterModalite?.();
    this.arreterModalite = modal ? activerModalitePanneau(this.panneau.current!, this.fermer) : undefined;
  }

  componentDidUpdate(precedent: CadrePanneauProps, _etat: { etroit: boolean }, focusInterne: boolean): void {
    this.synchroniserModalite();
    if (precedent.ouvert && !this.props.ouvert && (this.fermetureDemandee || focusInterne)) {
      const cible = this.props.retourFocus ? this.props.retourFocus() : this.focusOuverture;
      if (cible instanceof HTMLElement && cible.isConnected) cible.focus();
    }
    this.fermetureDemandee = false;
  }

  private echap = (e: KeyboardEvent<HTMLElement>): void => {
    if (!this.props.ouvert || this.state.etroit || e.defaultPrevented || e.nativeEvent.isComposing) return;
    if (e.key !== 'Escape' || !(e.target instanceof Node) || !e.currentTarget.contains(e.target)) return;
    e.preventDefault();
    this.fermer();
  };

  render() {
    const { id, libelle, ouvert, children } = this.props;
    const modal = ouvert && this.state.etroit;
    return (
      <section ref={this.panneau} id={id} className="rk-panneau-onglets" aria-label={libelle} hidden={!ouvert}
        role={modal ? 'dialog' : 'complementary'} aria-modal={modal ? true : undefined} onKeyDown={this.echap}>
        {children(this.fermer)}
      </section>
    );
  }
}

/** Panneau droit avec un volet par onglet, modal sous 600 px. */
export function PanneauOnglets({
  id, onglets = ongletsParDefaut, actif, onActif, ouvert, onOuvert, panneaux,
  libelle = libellePanneau, libelleFermer = libelleFermerPanneau, retourFocus,
}: PanneauOngletsProps) {
  const base = `panneau-onglets-${useId()}`;
  const courant = onglets.find((o) => o.id === actif)?.id;
  const focalisable = courant ?? onglets[0]?.id;
  const idOnglet = (cle: string) => `${base}-onglet-${encodeURIComponent(cle)}`;
  const idPanneau = (cle: string) => `${base}-panneau-${encodeURIComponent(cle)}`;

  function choisir(cle: string): void {
    if (cle !== actif) onActif(cle);
  }

  function clavier(e: KeyboardEvent<HTMLDivElement>): void {
    const cible = deplacerOnglet(e, e.currentTarget);
    if (cible !== null) choisir(onglets[cible]!.id);
  }

  return (
    <CadrePanneau id={id ?? base} libelle={libelle} ouvert={ouvert} retourFocus={retourFocus}
      onFermer={() => onOuvert(false)}>
      {(fermer) => (
        <div className="rk-panneau-onglets-interieur">
          <header className="rk-panneau-onglets-entete">
            <div role="tablist" className="rk-onglets-liste" aria-label={libelle} onKeyDown={clavier}>
              {onglets.map((o) => (
                <button key={o.id} id={idOnglet(o.id)} type="button" role="tab" className="rk-onglet"
                  aria-selected={o.id === courant} aria-controls={idPanneau(o.id)}
                  tabIndex={o.id === focalisable ? 0 : -1} onClick={() => choisir(o.id)}>
                  {o.libelle}{o.compte !== undefined && <span className="rk-onglet-compte">{o.compte}</span>}
                </button>
              ))}
            </div>
            <button type="button" className="rk-bouton-icone rk-panneau-onglets-fermer"
              aria-label={libelleFermer} onClick={fermer}><Icone nom="fermer" /></button>
          </header>
          {onglets.map((o) => (
            <div key={o.id} id={idPanneau(o.id)} role="tabpanel" className="rk-panneau-onglets-corps"
              aria-labelledby={idOnglet(o.id)} tabIndex={0} hidden={o.id !== courant}>
              {typeof panneaux === 'function' ? panneaux(o.id) : panneaux[o.id]}
            </div>
          ))}
        </div>
      )}
    </CadrePanneau>
  );
}
