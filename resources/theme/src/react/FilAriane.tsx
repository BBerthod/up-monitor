import { LienRadiank } from './lien';
import type { EtapeFil } from './types';

export function FilAriane({ fil, titre, libelle = "Fil d'Ariane" }: {
  fil: readonly EtapeFil[];
  titre: string;
  libelle?: string | undefined
}) {
  return (
    <div className="rk-fil">
      <h1 className="rk-sr">{titre}</h1>
      <nav aria-label={libelle}><ol>{fil.map((etape, i) => (
        <li key={i}>{i === fil.length - 1
          ? <strong aria-current="page">{etape.libelle}</strong>
          : etape.href
            ? <LienRadiank href={etape.href} actif={false}>{etape.libelle}</LienRadiank>
            : etape.libelle}</li>
      ))}</ol></nav>
    </div>
  );
}
