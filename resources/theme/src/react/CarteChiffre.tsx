import { Sparkline } from './Sparkline';
import {
  classeVariationChiffre,
  decrireVariation,
  type CarteChiffreProps,
} from '../charte/carte-chiffre';
export type { CarteChiffreProps } from '../charte/carte-chiffre';
export function CarteChiffre({
  libelle,
  valeur,
  variation,
  haussePositive = true,
  chargement = false,
  sparkline,
}: CarteChiffreProps) {
  return (
    <div
      className="rk-chiffre"
      aria-busy={chargement}
    >
      <p>{libelle}</p>
      {chargement ? (
        <p role="status">Chargement…</p>
      ) : valeur == null || valeur === '' ? (
        <p>Aucune donnée</p>
      ) : (
        <>
          <div className="rk-chiffre-mesure">
            <p className="rk-chiffre-valeur">{valeur}</p>
            {variation !== undefined && Number.isFinite(variation) && (
              <p
                className={`rk-chiffre-variation ${classeVariationChiffre(variation, haussePositive)}`}
              >
                {decrireVariation(variation, haussePositive)}
              </p>
            )}
          </div>
          {sparkline && <Sparkline {...sparkline} />}
        </>
      )}
    </div>
  );
}
