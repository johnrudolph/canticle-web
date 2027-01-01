import type { InfrastructureType } from '@/types/game';

/**
 * Single source of truth for how each Infrastructure type reads in the
 * UI — label, and what it actually does. Descriptions are copied
 * verbatim from rules/rules.md (Infrastructure tokens section): never
 * paraphrase them, and update both together. Used both as a hover tooltip when placing one and as the
 * explicit description in a Location's spotlight.
 */
export const INFRASTRUCTURE_LABELS: Record<InfrastructureType, string> = {
    monolith_shard: '✨ Monolith Shard',
    road: '🧱 Road',
    walls: '🏰 Walls',
    fruit_tree: '🌳 Fruit tree',
};

export const INFRASTRUCTURE_DESCRIPTIONS: Record<InfrastructureType, string> = {
    monolith_shard:
        'There can only be 1 Shard per space. These have no intrinsic effect, but many magical Relics interact with Shards.',
    road: 'It always costs 1 action to move. But when a Wanderer moves into a space containing a Road, they may continue to an adjacent space that also contains a road for free. If multiple contiguous spaces contain roads, the Wanderer may be able to traverse many spaces for just 1 action. A space that contains roads also produces the symbols of all other spaces with roads that connect to that spaces. Example: Spaces A, B, and C are contiguous and all contain roads. Space C proudces 🐾, and so thus all 3 spaces produce 🐾. If a Golem card or Location causes a Wanderer to move, they may take advantage of Roads as usual.',
    walls: 'The Golem cannot enter spaces with Walls. When placing Walls: 1. You cannot place it on the Golem’s space 2. You cannot trap the Golem. The Golem must be able to reach all Locations that do not have Walls.',
    fruit_tree:
        'When Wanderers start their turn on this space, they gain 1 action that they must use on this turn.',
};

/** Verbatim from rules/rules.md (End of Turn) — same rule as above. */
export const END_OF_TURN_INFRASTRUCTURE_RULE =
    'Finally, the Emperor will play 1 Infrastructure Token from their Infrastructure Pool onto any valid space, if they have one.';
