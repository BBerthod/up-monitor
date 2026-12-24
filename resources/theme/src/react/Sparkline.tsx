import { GraphSvg } from './GraphSvg';
import type { SparklineProps } from '../graphiques/props';

export function Sparkline(props: SparklineProps) {
  return <GraphSvg genre="sparkline" graphique={props} />;
}
