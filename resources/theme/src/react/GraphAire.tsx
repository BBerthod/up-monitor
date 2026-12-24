import { GraphSvg } from './GraphSvg';
import type { GraphAireProps } from '../graphiques/props';

export function GraphAire(props: GraphAireProps) {
  return <GraphSvg genre="aire" graphique={props} />;
}
