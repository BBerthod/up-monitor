import { CONTAINER_GROUP_ORDER, type ContainerGroup } from '@/Types/containers'

// Series hue names, in the order of CONTAINER_GROUP_ORDER (dokploy, databases, apps, compose).
// No coral: a wall of coral tiles reads as an alert, and most services are apps.
const GROUP_HUES = ['or', 'ciel', 'lilas', 'sauge'] as const

export const GROUP_TINT = Object.fromEntries(
    CONTAINER_GROUP_ORDER.map((group, index) => [group, `var(--teinte-${GROUP_HUES[index]})`]),
) as Record<ContainerGroup, string>

export const GROUP_TINT_TEXT = Object.fromEntries(
    CONTAINER_GROUP_ORDER.map((group, index) => [group, `var(--teinte-${GROUP_HUES[index]}-texte)`]),
) as Record<ContainerGroup, string>
