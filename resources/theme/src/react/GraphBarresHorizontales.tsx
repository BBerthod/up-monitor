import { GraphSvg } from './GraphSvg';
import type { GraphBarresHorizontalesProps } from '../graphiques/props';

export function GraphBarresHorizontales(props: GraphBarresHorizontalesProps) {
  return <GraphSvg genre="horizontal" graphique={props} />;
}
