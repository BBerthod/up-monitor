import { describe, expect, it } from 'vitest'
import { keywordPagePath, indexVerdictLabel } from './keywordSeo'

describe('keyword page display', () => {
    it('shows paths without losing query strings or fragments', () => {
        expect(keywordPagePath('https://example.com/en/guide?source=seo#topic')).toBe('/en/guide?source=seo#topic')
        expect(keywordPagePath('https://example.com')).toBe('/')
        expect(keywordPagePath('/en/guide')).toBe('/en/guide')
    })
    it.each([
        ['PASS', 'Indexed'], ['NEUTRAL', 'Not indexed'], ['FAIL', 'Indexing issue'],
        ['PARTIAL', 'Partially indexed'], ['VERDICT_UNSPECIFIED', 'Not inspected'],
        [null, 'Not inspected'], [undefined, 'Not inspected'], ['NEW_VERDICT', 'Unknown status'],
    ])('shows a readable label for %s', (verdict, label) => {
        expect(indexVerdictLabel(verdict)).toBe(label)
    })
})
