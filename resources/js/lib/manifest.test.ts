// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { describe, test } from 'node:test'

const read = (path: string) => readFileSync(path)
const size = (path: string) => {
    const png = read(path)
    return { width: png.readUInt32BE(16), height: png.readUInt32BE(20) }
}

describe('app icons', () => {
    const manifest = JSON.parse(read('public/manifest.json').toString('utf8'))

    test('the manifest declares the three icons, each file at its announced size', () => {
        assert.deepEqual(
            manifest.icons.map((i: { sizes: string; purpose: string; type: string }) => [i.sizes, i.purpose, i.type]),
            [
                ['192x192', 'any', 'image/png'],
                ['512x512', 'any', 'image/png'],
                ['512x512', 'maskable', 'image/png'],
            ],
        )
        for (const icon of manifest.icons) {
            const [w, h] = icon.sizes.split('x').map(Number)
            assert.deepEqual(size(`public${icon.src.split('?')[0]}`), { width: w, height: h }, icon.src)
        }
    })

    test('every icon URL carries the content hash of its file', () => {
        const icons = [...manifest.icons, ...manifest.shortcuts.flatMap((s: { icons: { src: string }[] }) => s.icons)]
        for (const icon of icons) {
            const path = icon.src.split('?')[0]
            const hash = createHash('sha256').update(read(`public${path}`)).digest('hex').slice(0, 8)
            assert.equal(icon.src, `${path}?v=${hash}`, `expected ${path}?v=${hash}, run npm run icons:version`)
        }
    })

    test('every icon reference outside the manifest carries the content hash of its file', () => {
        const references = [
            { file: 'public/sw.js', count: 1 },
            { file: 'resources/views/app.blade.php', count: 3 },
        ]
        for (const { file, count } of references) {
            const found = [...read(file).toString('utf8').matchAll(/\/icons\/([\w.-]+?)\.png(?:\?v=[0-9a-f]{8})?/g)]
            assert.equal(found.length, count, `${file}: expected ${count} icon references`)
            for (const [url, name] of found) {
                const hash = createHash('sha256').update(read(`public/icons/${name}.png`)).digest('hex').slice(0, 8)
                assert.equal(url, `/icons/${name}.png?v=${hash}`, `${file}: expected /icons/${name}.png?v=${hash}, run npm run icons:version`)
            }
        }
    })

    test('the apple touch icon is 180x180 and linked from the layout', () => {
        assert.deepEqual(size('public/icons/apple-touch-icon.png'), { width: 180, height: 180 })
        assert.match(
            read('resources/views/app.blade.php').toString('utf8'),
            /rel="apple-touch-icon" href="\/icons\/apple-touch-icon\.png\?v=[0-9a-f]{8}"/,
        )
    })

    test('the SVG icons are the dark tile of the theme', () => {
        const source = read('resources/theme/src/marques/favicon-up.svg')
        assert.ok(read('public/icons/icon.svg').equals(source))
        assert.ok(read('public/favicon.svg').equals(source))
    })

    test('the "any" icons keep an alpha channel (transparent corners)', () => {
        for (const file of ['icon-192.png', 'icon-512.png']) {
            assert.equal(read(`public/icons/${file}`)[25], 6, file)
        }
    })
})
