import type { ReactNode } from 'react';
import { GraphSvg } from './GraphSvg';
import type { JaugeProps as JaugePropsBase } from '../graphiques/props';

export interface JaugeProps extends JaugePropsBase {
  centre?: ReactNode;
}

export function Jauge({ centre, ...graphique }: JaugeProps) {
  return <GraphSvg genre="jauge" graphique={graphique} centre={centre} />;
}
