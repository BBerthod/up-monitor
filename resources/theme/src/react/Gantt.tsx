import { GraphSvg } from './GraphSvg';
import type { GanttProps } from '../graphiques/props';

export function Gantt(props: GanttProps) {
  const graphique = {
    ...props,
    donnees: props.donnees.map(donnee => ({ ...donnee, valeurs: {} })),
  };
  return <GraphSvg genre="gantt" graphique={graphique} />;
}
