// Test-only resolver hook for `node --test`: maps the `@/` alias (resources/js) to
// real files, so the pure helpers of Types/*.ts load without Vite. Never imported by the app.
import { register } from 'node:module'

register(new URL('./alias-hooks.mjs', import.meta.url))
