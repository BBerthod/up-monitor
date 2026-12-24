import { existsSync } from 'node:fs'
import { fileURLToPath, pathToFileURL } from 'node:url'

const root = fileURLToPath(new URL('../', import.meta.url))

export function resolve(specifier, context, nextResolve) {
    if (specifier.startsWith('@/')) {
        const base = root + specifier.slice(2)
        for (const candidate of [base, `${base}.ts`]) {
            if (existsSync(candidate) && candidate.endsWith('.ts')) {
                return nextResolve(pathToFileURL(candidate).href, context)
            }
        }
    }
    return nextResolve(specifier, context)
}
