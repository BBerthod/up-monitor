// English labels for the texts the Radiank design system ships in French. Spread them
// onto the matching component with v-bind so no French default reaches the screen.

export const closeLabel = 'Close'

export const emptyTableLabel = 'No data'

export const paginationLabels = {
    libellePrecedent: 'Previous',
    libelleSuivant: 'Next',
    libelleResume: (current: number, total: number) => `Page ${current} of ${total}`,
    libellePage: (page: number) => `Page ${page}`,
}

export const clearableLabels = {
    libelleEffacer: (label: string) => `Clear ${label}`,
}
