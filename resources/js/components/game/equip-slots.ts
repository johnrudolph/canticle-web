import type { EquipSlot } from '@/types/game';

/** The physical mat's 5 slots. */
export const BASE_EQUIP_SLOTS: EquipSlot[] = [
    'body',
    'mind',
    'hand_left',
    'hand_right',
    'bag',
];

/**
 * An expansive mind: "You can add two more Mind cards to this slot."
 * The engine only accepts mind_2/mind_3 while it occupies 'mind'
 * itself (GameEngine::equipRelic).
 */
export const EXPANSIVE_MIND_KEY = 'an-expansive-mind';

const EXTRA_MIND_SLOTS: EquipSlot[] = ['mind_2', 'mind_3'];

type Equipped = Partial<Record<EquipSlot, string | null>> | null | undefined;

function hasExpansiveMind(equipped: Equipped): boolean {
    return equipped?.mind === EXPANSIVE_MIND_KEY;
}

/** Slots to render on a mat: the base 5, plus the extra Mind slots while An expansive mind is equipped or they still hold something. */
export function visibleEquipSlots(equipped: Equipped): EquipSlot[] {
    const extras = EXTRA_MIND_SLOTS.filter(
        (slot) => hasExpansiveMind(equipped) || !!equipped?.[slot],
    );
    const mindIndex = BASE_EQUIP_SLOTS.indexOf('mind');

    return [
        ...BASE_EQUIP_SLOTS.slice(0, mindIndex + 1),
        ...extras,
        ...BASE_EQUIP_SLOTS.slice(mindIndex + 1),
    ];
}

/** Which equip slots a Relic of the given card slot (Body/Mind/Hand/Bag) may go into. */
export function equipSlotsForRelic(
    relicSlot: string,
    equipped: Equipped,
): EquipSlot[] {
    switch (relicSlot) {
        case 'Body':
            return ['body'];
        case 'Mind':
            return hasExpansiveMind(equipped)
                ? ['mind', ...EXTRA_MIND_SLOTS]
                : ['mind'];
        case 'Bag':
            return ['bag'];
        case 'Hand':
            return ['hand_left', 'hand_right'];
        default:
            return [];
    }
}
