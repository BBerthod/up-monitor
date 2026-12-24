import { GraphSvg } from './GraphSvg';
import type { GraphBarresProps } from '../graphiques/props';

export function GraphBarres(props: GraphBarresProps) {
  return <GraphSvg genre="barres" graphique={props} />;
}
