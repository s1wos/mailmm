import { createLucideIcon } from '@lucide/vue'

// Draw directly on the 16px grid used beside message subjects.
export const TrashCan = createLucideIcon({
    name: 'trash-can',
    size: 16,
    node: [
        ['path', { d: 'M2.5 4.5h11M6 4.5V3a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v1.5' }],
        ['path', { d: 'm4 4.5.6 8.3A1.3 1.3 0 0 0 5.9 14h4.2a1.3 1.3 0 0 0 1.3-1.2l.6-8.3' }],
    ],
})

export const MoveToInbox = createLucideIcon({
    name: 'move-to-inbox',
    size: 16,
    node: [
        ['path', { d: 'M8 1.75v5.5M5.75 5 8 7.25 10.25 5' }],
        ['path', { d: 'M4.5 6.5h-1L2 10v3a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-3l-1.5-3.5h-1' }],
        ['path', { d: 'M2 10h3.5l1 1.5h3l1-1.5H14' }],
    ],
})
