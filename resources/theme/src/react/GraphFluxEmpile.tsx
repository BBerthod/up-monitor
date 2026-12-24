import { GraphSvg } from './GraphSvg';
import type { GraphFluxEmpileProps } from '../graphiques/props';

export function GraphFluxEmpile(props: GraphFluxEmpileProps) {
  return <GraphSvg genre="flux" graphique={props} />;
}
