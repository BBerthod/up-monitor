// Run with `npm run test:unit` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { TEXTES_GRAPHIQUE } from '../../theme/src/graphiques/svg.ts'
import { CHART_TEXTS } from './chartTexts.ts'

describe('CHART_TEXTS', () => {
    test('translates every text the design system charts show', () => {
        assert.deepEqual(Object.keys(CHART_TEXTS).sort(), Object.keys(TEXTES_GRAPHIQUE).sort())
    })

    test('reads in English', () => {
        assert.equal(CHART_TEXTS.periode('Dec 4 – Dec 6', 'Down'), 'Period Dec 4 – Dec 6: Down')
        assert.equal(CHART_TEXTS.repere('Dec 8', 'Migration'), 'Marker Dec 8: Migration')
        assert.equal(CHART_TEXTS.resumeSparkline('CPU', '12 %', '40 %', '30 %'), 'CPU: from 12 % to 40 %, latest 30 %')
    })
})
