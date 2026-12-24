import {
  couleur, couleurCategorie, dateCourte, textesGraphique, valeur, valeurPresente, type GraphProps, type Genre,
} from './svg';

export function resume(props: GraphProps, genre?: Genre): string {
  if (props.libelle) return props.libelle;
  const textes = textesGraphique(props.textes);
  if (!props.donnees.length) return textes.aucuneDonnee;
  const formater = props.formatValeur ?? String;
  if (genre === 'sparkline') {
    return props.series.map(serie => {
      const valeurs = props.donnees.flatMap(donnee => {
        const nombre = valeurPresente(donnee, serie);
        return nombre === undefined ? [] : [nombre];
      });
      if (!valeurs.length) return `${serie.nom} : ${textes.valeurManquante}`;
      const min = Math.min(...valeurs);
      const max = Math.max(...valeurs);
      const derniere = valeurs.at(-1)!;
      return textes.resumeSparkline(serie.nom, formater(min), formater(max), formater(derniere));
    }).join('; ');
  }
  return props.donnees.map(donnee => {
    if (donnee.debut !== undefined && donnee.fin !== undefined) {
      return `${donnee.nom} : ${dateCourte(donnee.debut)} – ${dateCourte(donnee.fin)}`;
    }
    const valeurs = props.series.map(serie => {
      const nombre = valeurPresente(donnee, serie);
      return `${serie.nom} ${nombre === undefined ? textes.valeurManquante : formater(nombre)}`;
    });
    return `${donnee.nom} : ${valeurs.join(', ')}`;
  }).join('; ');
}

export function total(props: GraphProps): string {
  const serie = props.series[0];
  const somme = props.donnees.reduce((nombre, donnee) => nombre + (serie ? Math.max(0, valeur(donnee, serie)) : 0), 0);
  return (props.formatValeur ?? String)(somme);
}

export function valeurJauge(props: GraphProps): string {
  const donnee = props.donnees[0];
  const serie = props.series[0];
  const nombre = donnee && serie ? valeur(donnee, serie) : 0;
  return (props.formatValeur ?? String)(nombre);
}

export function legende(genre: Genre, props: GraphProps) {
  if (props.legende === false || genre === 'sparkline' || genre === 'jauge' || genre === 'gantt') return [];
  if (genre === 'beignet') {
    return props.donnees.map((donnee, index) => ({
      nom: donnee.nom,
      couleur: couleurCategorie(props, index),
      valeur: (props.formatValeur ?? String)(props.series[0] ? valeur(donnee, props.series[0]) : 0),
    }));
  }
  return props.series.map((serie, index) => ({ nom: serie.nom, couleur: couleur(serie, index), valeur: '' }));
}

/** Réserves HTML identiques pour les deux frameworks et le rendu de référence. */
export function classeGraphique(genre: Genre): string {
  return `rk-graph rk-graph-${genre}`;
}
