// Renders the app icons from public/icons/icon.svg. Run with `npm run icons`.
import { readFileSync } from 'node:fs'
import { chromium } from '@playwright/test'
import { versionIcons } from './version-icons.mjs'

const source = readFileSync('public/icons/icon.svg', 'utf8')
const tile = source.match(/<rect [^>]*rx="[^>]*\/>/)?.[0]
if (!tile) {
    throw new Error('public/icons/icon.svg no longer contains the expected tile <rect>.')
}
const inner = source.slice(source.indexOf(tile) + tile.length, source.lastIndexOf('</svg>'))
const open = source.slice(0, source.indexOf(tile))

// Full-bleed square: no rounded corners, no border, drawing scaled into the safe zone.
const fullBleed = (scale) =>
    `${open}<rect width="64" height="64" fill="#121614"/>` +
    `<g transform="translate(32 32) scale(${scale}) translate(-32 -32)">${inner}</g></svg>`

const icons = [
    ['icon-192.png', 192, source],
    ['icon-512.png', 512, source],
    ['icon-512-maskable.png', 512, fullBleed(0.7083)],
    ['apple-touch-icon.png', 180, fullBleed(0.8889)],
]

const browser = await chromium.launch()
try {
    const page = await browser.newPage()
    for (const [file, size, svg] of icons) {
        await page.setViewportSize({ width: size, height: size })
        await page.setContent(
            `<style>html,body{margin:0;background:transparent}svg{display:block;width:${size}px;height:${size}px}</style>${svg}`,
        )
        await page.screenshot({ path: `public/icons/${file}`, omitBackground: true })
    }
} finally {
    await browser.close()
}

versionIcons()
