import { BarChart, CustomChart, HeatmapChart, LineChart, PieChart, ScatterChart } from 'echarts/charts';
import { AriaComponent, GraphicComponent, GridComponent, LegendComponent, MarkLineComponent, MarkPointComponent, TitleComponent, TooltipComponent, VisualMapComponent } from 'echarts/components';
import { init, registerTheme, use } from 'echarts/core';
import { LabelLayout, LegacyGridContainLabel } from 'echarts/features';
import { SVGRenderer } from 'echarts/renderers';
import { nomTheme, themeEcharts } from './theme';

/**
 * ECharts en import ciblé : les séries, composants et fonctions qu'utilisent les fabriques de `src/graphiques`, rendu SVG,
 * et les deux thèmes de la charte. L'enveloppe `GraphECharts` charge ce module à la demande (import dynamique) : aucun point
 * d'entrée ne doit l'importer statiquement. Une option qui demande autre chose (radar, dataZoom…) : l'application
 * l'enregistre elle-même avec `use` de `echarts/core` avant le premier rendu.
 */
use([
  BarChart, CustomChart, HeatmapChart, LineChart, PieChart, ScatterChart,
  AriaComponent, GraphicComponent, GridComponent, LegendComponent, MarkLineComponent, MarkPointComponent, TitleComponent, TooltipComponent, VisualMapComponent,
  LabelLayout, LegacyGridContainLabel, SVGRenderer,
]);

registerTheme(nomTheme('clair'), themeEcharts('clair'));
registerTheme(nomTheme('sombre'), themeEcharts('sombre'));

export { init };
