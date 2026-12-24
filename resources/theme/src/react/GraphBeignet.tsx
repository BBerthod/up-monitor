import { GraphSvg } from './GraphSvg';
import type { GraphBeignetProps } from '../graphiques/props';

export function GraphBeignet(props: GraphBeignetProps) {
  return <GraphSvg genre="beignet" graphique={props} />;
}
