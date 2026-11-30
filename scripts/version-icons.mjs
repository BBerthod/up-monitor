// Appends a content hash to every icon URL of public/manifest.json, public/sw.js and resources/views/app.blade.php. Run with `npm run icons:version`.
// Chrome 144+ only sees an icon change of an installed web app when the manifest's icon URLs change;
// a bare icon URL elsewhere (service worker, layout) can be served from a stale CDN or cache copy.
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { pathToFileURL } from 'node:url'

const hashOf = (file) => createHash('sha256').update(readFileSync(file)).digest('hex').slice(0, 8)

const files = ['public/manifest.json', 'public/sw.js', 'resources/views/app.blade.php']

export function versionIcons() {
    for (const file of files) {
        const source = readFileSync(file, 'utf8')
        const versioned = source.replace(
            /\/icons\/([\w.-]+?)\.png(?:\?v=[0-9a-f]{8})?/g,
            (_, name) => `/icons/${name}.png?v=${hashOf(`public/icons/${name}.png`)}`,
        )
        if (versioned !== source) {
            writeFileSync(file, versioned)
        }
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    versionIcons()
}
