export const DOMAIN_LABELS: Record<string, string> = {
    availability: 'Availability',
    seo_business: 'SEO & Business',
    infrastructure: 'Infrastructure',
    alerting: 'Alerting',
}

export function domainLabel(domain: string): string {
    return DOMAIN_LABELS[domain] ?? domain
}
