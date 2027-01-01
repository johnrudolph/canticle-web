export type RoleKey =
    | 'wanderer_a'
    | 'wanderer_b'
    | 'wanderer_c'
    | 'emperor'
    | 'golem';

export type EquipSlot =
    | 'body'
    | 'mind'
    | 'mind_2'
    | 'mind_3'
    | 'hand_left'
    | 'hand_right'
    | 'bag';

export interface RoleSummary {
    role_key: RoleKey;
    user_name: string | null;
    is_mine: boolean;
}

export type InfrastructureType =
    | 'monolith_shard'
    | 'road'
    | 'walls'
    | 'fruit_tree';

export interface BoardCell {
    location_key: string;
    placed_round: number;
    relics: string[];
    relics_face_up: string[];
    infrastructure: InfrastructureType[];
    tucked: string[];
}

export interface WandererState {
    cell: [number, number] | null;
    hp: number;
    actions_remaining: number;
    equipped: Record<EquipSlot, string | null>;
    holding: string[];
    move_blocked_this_turn: boolean;
    has_moved_this_turn: boolean;
    tucked_cards: Record<string, string[]>;
    was_ever_exhausted: boolean;
    golem_insight_used_this_round: boolean;
    laborers_jacket_used_this_round: boolean;
    pending_bonus_actions: number;
    /** Shame Zone counter (rules.md 2026-11-24 revision) — Shame no longer occupies a slot at all. */
    shame: number;
    /** Which slots are Burned, tracked independently of `equipped` — Calloused/Inflamed will lets a slot be Burned AND hold a Relic at once, so `equipped[slot]` alone can no longer say "is this slot burned." */
    burned_slots: string[];
}

export interface GolemCardEntry {
    key: string;
    tapped: boolean;
}

export interface GolemState {
    cell: [number, number] | null;
    shame: number;
    glyphs: string[];
    revealed: GolemCardEntry[];
    draw_pile_count: number;
    discard_pile_count: number;
}

export interface GameStateDto {
    wanderer_count: number;
    round: number;
    phase: 'setup' | 'emperor' | 'wanderer' | 'infrastructure' | 'finished';
    board: Record<string, BoardCell>;
    location_deck_count: number;
    location_hand: string[];
    location_hand_count: number;
    location_discard: string[];
    wanderers: Record<string, WandererState>;
    golem: GolemState;
    pending_setup_wanderers: RoleKey[];
    pending_golem_placement: boolean;
    wanderer_order: RoleKey[];
    active_wanderer_role: RoleKey | null;
    active_wanderer_relic_reasons: Record<string, string | null>;
    actions_per_wanderer_turn: number;
    golem_cards_per_turn: number;
    infrastructure_pool: Record<InfrastructureType, number>;
    infrastructure_placed_this_turn: number;
    infrastructure_placed_this_turn_log: {
        cell: [number, number];
        type: InfrastructureType;
    }[];
    infrastructure_cap_this_turn: number;
    prophecy: number;
    golem_skipped: boolean;
    pending_invigoration: RoleKey | null;
    pending_rift_in_time: RoleKey | null;
    pending_epiphany: RoleKey | null;
    pending_golem_card_choice: {
        type: 'trash_relic' | 'move_direction';
        card_key: string;
        awaiting: RoleKey[];
        /** Spaces each awaiting Wanderer may move to (move_direction only). */
        options: Partial<Record<RoleKey, [number, number][]>> | null;
    } | null;
    /** Always 'burn_token' now — Shame no longer needs a slot choice at all (see WandererState.shame). */
    pending_status_token_choices: {
        role: RoleKey;
        token: 'burn_token';
    }[];
    pending_rush_of_companionship: {
        awaiting: RoleKey[];
    } | null;
    location_just_built_cell: [number, number] | null;
    parallel_used_this_round: boolean;
    outcome: 'elite_victory' | 'simple_victory' | 'defeat' | null;
}

export interface LocationCatalogEntry {
    name: string;
    lore: string;
    back_text: string | null;
    produces: string | null;
    produces_emoji: string | null;
    costs: string[];
    relic_count: number;
    is_starter: boolean;
    is_advanced: boolean;
}

export interface RelicCatalogEntry {
    name: string;
    effect: string;
    slot: 'Body' | 'Mind' | 'Hand' | 'Bag' | '';
    slot_emoji: string;
    symbol: string;
    location_name: string | null;
    is_event: boolean;
    is_bound: boolean;
    is_action: boolean;
}

export interface GolemCardCatalogEntry {
    name: string;
    action: string;
}

export interface GlyphCatalogEntry {
    name: string;
    type: string;
    description: string;
}

export interface GameLogEntry {
    id: number;
    type: string;
    role_key: RoleKey | null;
    payload: Record<string, unknown>;
    created_at: string | null;
}

export interface GameSummary {
    id: number;
    code: string;
    status: 'lobby' | 'active' | 'finished' | 'abandoned';
    wanderer_count: number;
    golem_enabled: boolean;
    exclude_advanced_locations: boolean;
    emperor_picks_starting_locations: boolean;
    starting_location_keys: string[] | null;
    is_host: boolean;
    my_roles: RoleKey[];
    roles: RoleSummary[];
    state: GameStateDto | null;
    location_catalog: Record<string, LocationCatalogEntry>;
    relic_catalog: Record<string, RelicCatalogEntry>;
    golem_card_catalog: Record<string, GolemCardCatalogEntry>;
    glyph_catalog: Record<string, GlyphCatalogEntry>;
    events: GameLogEntry[];
}

export interface GamePollResponse {
    status: 'lobby' | 'active' | 'finished' | 'abandoned';
    wanderer_count: number;
    golem_enabled: boolean;
    exclude_advanced_locations: boolean;
    emperor_picks_starting_locations: boolean;
    starting_location_keys: string[] | null;
    is_host: boolean;
    my_roles: RoleKey[];
    roles: RoleSummary[];
    state: GameStateDto | null;
    location_catalog: Record<string, LocationCatalogEntry>;
    relic_catalog: Record<string, RelicCatalogEntry>;
    golem_card_catalog: Record<string, GolemCardCatalogEntry>;
    glyph_catalog: Record<string, GlyphCatalogEntry>;
    events: GameLogEntry[];
    /** Only present in the direct response to a peek_location_deck move — never via polling. */
    revealed_location_deck?: string[];
}
