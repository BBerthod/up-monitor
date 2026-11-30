import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { ICONES } from '../../../theme/src/charte/icones'

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }))
vi.mock('@/Composables/useAuth', () => ({ useAuth: () => ({ isAdmin: { value: false } }) }))

import { navIcon } from './navEntries'
import { navContextFor } from './navMap'

describe('navIcon', () => {
    it('renders the catalogue icon as a design system Icone and passes the shell attrs on', () => {
        const wrapper = mount(navIcon('cloche-sonne'), { attrs: { class: 'rk-icone', 'aria-hidden': 'true' } })
        const svg = wrapper.get('svg')
        expect(svg.classes()).toContain('rk-icone')
        expect(svg.findAll('path').map((p) => p.attributes('d'))).toEqual([...ICONES['cloche-sonne'].matchAll(/ d="([^"]+)"/g)].map((m) => m[1]))
        expect(svg.attributes('aria-hidden')).toBe('true')
    })

    it('hands back the same component for the same name', () => {
        expect(navIcon('grille')).toBe(navIcon('grille'))
    })
})

describe('navContextFor', () => {
    it('names a catalogue icon for the matching entry', () => {
        expect(navContextFor('/dashboard')?.icon).toBe('grille')
        expect(navContextFor('/notification-logs?page=2')?.icon).toBe('cloche-sonne')
    })
})
