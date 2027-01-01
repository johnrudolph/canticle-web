<?php

use App\Game\Board;
use App\Game\Catalog\LocationCatalog;
use App\Game\Catalog\RelicCatalog;
use App\Game\GameEngine;
use App\Game\GameSetup;
use App\Game\GameState;
use App\Game\InvalidMoveException;
use App\Game\RelicDealer;
use App\Game\RoleKeys;

/**
 * Starts a fresh 2-Wanderer game, places both Wanderers and the Golem on
 * the starting hub cell [1,0] (adjacent to every other starting cell), and
 * returns the resulting state. Shared setup for most tests below.
 */
function startedGame(): GameState
{
    $state = GameSetup::create(2);

    // The 6 starting Locations are dealt randomly — swap out any whose
    // own mechanic would make an unrelated test nondeterministic for a
    // neutral stand-in. Tests that specifically want one of these set
    // board[...]['location_key'] explicitly anyway.
    //   - Catacombs and Exile both block entry outright (Exile unless
    //     the Wanderer already has 3 Shame tokens, which is never true
    //     by default).
    //   - Beds of poison deals surprise damage on entry.
    //   - Golem sanctuary silently tucks (instead of trashing) any
    //     healing Relic used there — and the Golem and both Wanderers
    //     start on the same hub cell by default, so this would hijack
    //     any other heal-Relic test that happens to land on the hub.
    //   - House of Cryptids tucks a Golem card every time the Wanderer
    //     phase ends while all Wanderers share the Golem's space —
    //     true by default at the hub, so this would silently consume
    //     draw_pile cards in any test ending a turn there.
    //   - Library satisfies any build cost from anywhere on the board
    //     (not just adjacency), so its mere presence breaks any test
    //     asserting a cost-based rejection.
    //   - Defenders' Guild tucks Golem cards itself — any test that
    //     plants its own Defenders' Guild at a specific cell (to test
    //     that mechanic directly) needs to be the ONLY one on the board,
    //     since the engine always tucks at the first one found.
    //   - Monolith and Field auto-place a Monolith Shard/Fruit tree
    //     fixture (has_shard/has_tree) the moment they're placed on the
    //     board, which would make any test asserting an exact
    //     infrastructurePool count nondeterministic depending on
    //     whether the shuffle happened to pick them.
    //   - Cathedral/Purification pools/Fragile Chapel all produce 📖 —
    //     several Divine-prefixed Relics double their effect on a 📖
    //     space, which would make any test with a fixed expected amount
    //     nondeterministic depending on whether one of these landed at
    //     the hub (Catacombs is already excluded above for its own
    //     reason, but also happens to produce 📖).
    // Swapping a cell's location_key alone doesn't undo a fixture it
    // already placed during GameSetup::create() — explicitly strip any
    // infrastructure on a swapped cell and restore it to the pool.
    $board = $state->board;
    $pool = $state->infrastructurePool;
    foreach ($board as $key => $entry) {
        if (in_array($entry['location_key'], ['catacombs', 'exile', 'beds-of-poison', 'golem-sanctuary', 'house-of-cryptids', 'library', 'defenders-guild', 'monolith', 'field', 'cathedral', 'purification-pools', 'fragile-chapel'], true)) {
            foreach ($entry['infrastructure'] as $fixtureType) {
                $pool[$fixtureType]++;
            }
            $board[$key] = [...$entry, 'location_key' => 'artists-hovel', 'infrastructure' => []];
        }
    }
    $state = $state->with(['board' => $board, 'infrastructurePool' => $pool]);

    foreach (RoleKeys::wanderers(2) as $role) {
        [$state] = GameEngine::apply($state, $role, ['type' => 'choose_starting_cell', 'cell' => [1, 0]]);
    }

    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'choose_golem_cell', 'cell' => [1, 0]]);

    return $state;
}

/**
 * Fire storm/Roar/Sacrifice of Possessions can force a mid-Golem-phase
 * choice from any/all active Wanderers (see pendingGolemCardChoice) —
 * tests that just want to get through a round regardless of which
 * cards a real shuffled deck happens to draw call this after every
 * end_wanderer_turn to clear it with an arbitrary valid choice, same
 * as the engine's own pre-interactive auto-pick would have.
 */
function resolveAnyPendingGolemCardChoice(GameState $state): GameState
{
    // A fresh/sparse mat can trigger a Burn slot choice too
    // (applyStatusToken) — drained the same "pick any valid answer so
    // the test's own point holds regardless of which cards came up"
    // way. Looped alongside pendingGolemCardChoice (not just once
    // before it) since resuming the rest of a paused Golem phase could
    // in principle surface another one.
    while ($state->pendingStatusTokenChoices !== [] || $state->pendingGolemCardChoice !== null) {
        while ($state->pendingStatusTokenChoices !== []) {
            $role = $state->pendingStatusTokenChoices[0]['role'];
            $slot = (string) array_search(null, $state->wanderers[$role]['equipped'], true);
            [$state] = GameEngine::apply($state, $role, [
                'type' => 'resolve_status_token_choice', 'slot' => $slot,
            ]);
        }

        if ($state->pendingGolemCardChoice === null) {
            break;
        }

        $pending = $state->pendingGolemCardChoice;
        $role = $pending['awaiting'][0];

        if ($pending['type'] === 'trash_relic') {
            $relicKey = collect($state->wanderers[$role]['equipped'])->first(
                fn ($v) => $v !== null && $v !== 'burn_token',
            );
            [$state] = GameEngine::apply($state, $role, [
                'type' => 'resolve_golem_card_choice', 'relic_key' => $relicKey,
            ]);
        } else {
            $cell = $state->wanderers[$role]['cell'];
            $direction = collect(Board::DIRECTIONS)->first(
                fn ($d) => array_key_exists(Board::key(Board::neighbor($cell, $d)), $state->board),
            );
            [$state] = GameEngine::apply($state, $role, [
                'type' => 'resolve_golem_card_choice', 'direction' => $direction,
            ]);
        }
    }

    return $state;
}

/**
 * Ends a Wanderer's turn, answers anything the Golem's end-of-turn cards
 * ask, and plays out the Emperor's end-of-turn
 * placement (normally a Road on the first space, which no test relying on
 * this helper cares about), so the game moves on to the next Wanderer or
 * the next round. Returns both moves' events.
 *
 * @return array{0: GameState, 1: list<array{type: string, role_key: ?string, payload: array<string, mixed>}>}
 */
function endWandererTurn(GameState $state, string $role): array
{
    [$state, $events] = GameEngine::apply($state, $role, ['type' => 'end_wanderer_turn']);
    $state = resolveAnyPendingGolemCardChoice($state);

    if ($state->phase === 'infrastructure') {
        // A whole game needs more tokens than there are Roads.
        $type = collect(['road', 'fruit_tree', 'monolith_shard'])->first(fn (string $type) => $state->infrastructurePool[$type] > 0);
        $cellKey = collect($state->board)->keys()->first(
            fn (string $key) => ! in_array('monolith_shard', $state->board[$key]['infrastructure'], true) || $type !== 'monolith_shard',
        );
        $cell = array_map(intval(...), explode(',', (string) $cellKey));
        [$state] = GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => $type, 'cell' => $cell]);
        [$state, $moreEvents] = GameEngine::apply($state, 'emperor', ['type' => 'end_infrastructure_step']);
        $events = [...$events, ...$moreEvents];
    }

    return [$state, $events];
}

/**
 * Puts a token from the pool straight onto the board, for tests about
 * what Infrastructure does rather than when the Emperor may place it.
 *
 * @param  array{0: int, 1: int}  $cell
 */
function withInfrastructure(GameState $state, string $type, array $cell): GameState
{
    $key = Board::key($cell);
    $pool = $state->infrastructurePool;
    $pool[$type]--;

    return $state->with([
        'board' => $state->boardWith($key, [...$state->board[$key], 'infrastructure' => [...$state->board[$key]['infrastructure'], $type]]),
        'infrastructurePool' => $pool,
    ]);
}

/** A game where wanderer_a has just ended their turn (with no Golem cards in the way). */
function awaitingInfrastructure(): GameState
{
    [$state] = GameEngine::apply(startedGame()->with(['golemSkipped' => true]), 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'end_wanderer_turn']);

    return $state;
}

test('setup deals a 5-card Emperor hand and places exactly 6 starting Locations', function () {
    $state = GameSetup::create(2);

    expect($state->locationHand)->toHaveCount(5)
        ->and($state->board)->toHaveCount(6)
        ->and($state->phase)->toBe('setup')
        ->and($state->round)->toBe(1);
});

test('setup finishes only once every Wanderer and the Golem have a cell', function () {
    $state = GameSetup::create(2);

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'choose_starting_cell', 'cell' => [1, 0]]);
    expect($state->phase)->toBe('setup');

    [$state, $events] = GameEngine::apply($state, 'wanderer_b', ['type' => 'choose_starting_cell', 'cell' => [1, 0]]);
    expect($state->phase)->toBe('setup')
        ->and($state->pendingGolemPlacement)->toBeTrue();

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'choose_golem_cell', 'cell' => [1, 0]]);
    expect($state->phase)->toBe('emperor')
        ->and(collect($events)->pluck('type'))->toContain('round_started');
});

test('a Wanderer cannot start on an unbuilt cell', function () {
    $state = GameSetup::create(2);

    GameEngine::apply($state, 'wanderer_a', ['type' => 'choose_starting_cell', 'cell' => [99, 99]]);
})->throws(InvalidMoveException::class);

test('playing a Location requires it to be in the Emperor hand', function () {
    $state = startedGame();

    GameEngine::apply($state, 'emperor', [
        'type' => 'play_location', 'location_key' => 'not-a-real-location', 'cell' => [1, -1],
    ]);
})->throws(InvalidMoveException::class, 'That Location is not in your hand.');

test('playing a Location onto an already-built space fails', function () {
    $state = startedGame();
    $locationKey = $state->locationHand[0];

    GameEngine::apply($state, 'emperor', ['type' => 'play_location', 'location_key' => $locationKey, 'cell' => [1, 0]]);
})->throws(InvalidMoveException::class, 'That space is already built.');

test('playing a Location enforces its adjacency resource cost', function () {
    $state = startedGame();

    // Find a hand Location with at least one cost, and verify it's rejected
    // next to a neighbor that doesn't produce that resource (if no such
    // Location is in hand this run, the test trivially passes nothing —
    // guard with a real assertion by searching the full catalog instead).
    $costed = collect(LocationCatalog::all())->first(fn ($l) => $l->costs !== []);
    expect($costed)->not->toBeNull('Expected at least one Location with a cost in the catalog.');

    // Force it into the hand so the test is deterministic regardless of shuffle.
    $state = $state->with(['locationHand' => [...$state->locationHand, $costed->key]]);

    $placeable = Board::placeableCells($state->board);
    $badCell = collect($placeable)->first(function ($cell) use ($state, $costed) {
        foreach ($costed->costs as $cost) {
            foreach (Board::occupiedNeighbors($cell, $state->board) as $neighbor) {
                $entry = $state->board[Board::key($neighbor)];
                if (LocationCatalog::find($entry['location_key'])->produces === $cost) {
                    return false;
                }
            }
        }

        return true;
    });

    expect($badCell)->not->toBeNull();

    GameEngine::apply($state, 'emperor', ['type' => 'play_location', 'location_key' => $costed->key, 'cell' => $badCell]);
})->throws(InvalidMoveException::class);

test('a successfully played Location deals its Relic pile and leaves the Emperor hand', function () {
    $state = startedGame();
    // Bazaar has its own dynamic dealing (tested separately) and would
    // make this assertion flaky, since its printed relicCount (parsed
    // from "1 of each type...") doesn't reflect what it actually deals.
    $costFree = collect(LocationCatalog::all())->first(fn ($l) => $l->costs === [] && $l->key !== 'bazaar');
    $state = $state->with(['locationHand' => [$costFree->key]]);

    $cell = Board::placeableCells($state->board)[0];

    [$state, $events] = GameEngine::apply($state, 'emperor', [
        'type' => 'play_location', 'location_key' => $costFree->key, 'cell' => $cell,
    ]);

    $cellKey = Board::key($cell);
    expect($state->board[$cellKey]['location_key'])->toBe($costFree->key)
        ->and($state->board[$cellKey]['relics'])->toHaveCount($costFree->relicCount)
        ->and($state->locationHand)->not->toContain($costFree->key)
        ->and($events[0]['type'])->toBe('location_played');
});

test('playing a has_shard Location (Monolith) places a Monolith Shard fixture for free and depletes the pool', function () {
    $state = startedGame();
    $monolith = LocationCatalog::find('monolith');
    expect($monolith->hasShard)->toBeTrue();

    $state = $state->with(['locationHand' => [$monolith->key]]);
    $poolBefore = $state->infrastructurePool['monolith_shard'];
    $cell = Board::placeableCells($state->board)[0];

    [$state, $events] = GameEngine::apply($state, 'emperor', [
        'type' => 'play_location', 'location_key' => $monolith->key, 'cell' => $cell,
    ]);

    $cellKey = Board::key($cell);
    expect($state->board[$cellKey]['infrastructure'])->toBe(['monolith_shard'])
        ->and($state->infrastructurePool['monolith_shard'])->toBe($poolBefore - 1)
        ->and(collect($events)->pluck('type'))->toContain('infrastructure_placed');
});

test('playing a has_tree Location (Field) places a Fruit tree fixture for free and depletes the pool', function () {
    $state = startedGame();
    $field = LocationCatalog::find('field');
    expect($field->hasTree)->toBeTrue();

    $state = $state->with(['locationHand' => [$field->key]]);
    $poolBefore = $state->infrastructurePool['fruit_tree'];
    $cell = Board::placeableCells($state->board)[0];

    [$state, $events] = GameEngine::apply($state, 'emperor', [
        'type' => 'play_location', 'location_key' => $field->key, 'cell' => $cell,
    ]);

    $cellKey = Board::key($cell);
    expect($state->board[$cellKey]['infrastructure'])->toBe(['fruit_tree'])
        ->and($state->infrastructurePool['fruit_tree'])->toBe($poolBefore - 1)
        ->and(collect($events)->pluck('type'))->toContain('infrastructure_placed');
});

test('a has_shard/has_tree Location gets no fixture once the relevant pool is exhausted', function () {
    $state = startedGame();
    $monolith = LocationCatalog::find('monolith');
    $state = $state->with([
        'locationHand' => [$monolith->key],
        'infrastructurePool' => [...$state->infrastructurePool, 'monolith_shard' => 0],
    ]);
    $cell = Board::placeableCells($state->board)[0];

    [$state, $events] = GameEngine::apply($state, 'emperor', [
        'type' => 'play_location', 'location_key' => $monolith->key, 'cell' => $cell,
    ]);

    $cellKey = Board::key($cell);
    expect($state->board[$cellKey]['infrastructure'])->toBe([])
        ->and(collect($events)->pluck('type'))->not->toContain('infrastructure_placed');
});

test('Bazaar deals 1 Relic per distinct branch already produced by the city, not its printed count', function () {
    $state = startedGame();
    $state = $state->with(['locationHand' => ['bazaar']]);

    $producedBranches = collect($state->board)
        ->map(fn ($entry) => LocationCatalog::find($entry['location_key'])->producesEmoji)
        ->filter()
        ->unique();

    $cell = Board::placeableCells($state->board)[0];
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'play_location', 'location_key' => 'bazaar', 'cell' => $cell]);

    $dealt = $state->board[Board::key($cell)]['relics'];

    expect(count($dealt))->toBeLessThanOrEqual($producedBranches->count());
    foreach ($dealt as $relicKey) {
        expect(RelicCatalog::find($relicKey)->symbol)->toBeIn($producedBranches->all());
    }
});

test('Beds of poison deals Relics from the 🌑 branch despite producing nothing itself', function () {
    // Beds of poison's "Relics" column is "6 🌑" but its own
    // produces_emoji is blank (it doesn't produce anything
    // adjacency-wise) — RelicDealer::deal() used to gate dealing
    // entirely on producesEmoji being non-null, so this Location dealt
    // zero Relics no matter what. Fixed by dealing from the branch
    // symbol parsed out of the "Relics" column itself
    // (Location::$dealsFromBranch), independent of production.
    // Dealt independently of actually placing it on the board — Beds of
    // poison costs adjacency to Dark + Agriculture, which startedGame()'s
    // neutral hub setup doesn't satisfy, and that adjacency check is a
    // separate concern from what this test is pinning down.
    $state = startedGame();
    $location = LocationCatalog::find('beds-of-poison');

    [$dealt] = RelicDealer::dealForLocation($state->relicDecks, $location, $state->board);

    expect($dealt)->not->toBeEmpty();
    foreach ($dealt as $relicKey) {
        expect(RelicCatalog::find($relicKey)->symbol)->toBe('🌑');
    }
});

test('Library deals 1 Relic per distinct branch already produced by the city, same as Bazaar', function () {
    // Same underlying bug and fix as Beds of poison above — Library's
    // "Relics" column ("1 Relic of each type already produced by the
    // city") is dynamic, city-wide dealing exactly like Bazaar's, just
    // worded with an extra word, so it's routed through the same
    // RelicDealer::dealBazaar().
    $state = startedGame();
    $state = $state->with(['locationHand' => ['library']]);

    $producedBranches = collect($state->board)
        ->map(fn ($entry) => LocationCatalog::find($entry['location_key'])->producesEmoji)
        ->filter()
        ->unique();

    $cell = Board::placeableCells($state->board)[0];
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'play_location', 'location_key' => 'library', 'cell' => $cell]);

    $dealt = $state->board[Board::key($cell)]['relics'];

    expect(count($dealt))->toBeLessThanOrEqual($producedBranches->count());
    foreach ($dealt as $relicKey) {
        expect(RelicCatalog::find($relicKey)->symbol)->toBeIn($producedBranches->all());
    }
});

test('only the Emperor may play a Location, and only during the emperor phase', function () {
    $state = startedGame();
    $key = $state->locationHand[0];
    $cell = Board::placeableCells($state->board)[0];

    GameEngine::apply($state, 'wanderer_a', ['type' => 'play_location', 'location_key' => $key, 'cell' => $cell]);
})->throws(InvalidMoveException::class, "It isn't your turn.");

test('ending the Emperor phase draws back up to 5 and starts the first Wanderer turn', function () {
    $state = startedGame();

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    expect($state->phase)->toBe('wanderer')
        ->and($state->locationHand)->toHaveCount(5)
        ->and($state->activeWandererRole())->toBe('wanderer_a')
        ->and($state->wanderers['wanderer_a']['actions_remaining'])->toBe(3)
        ->and(collect($events)->pluck('type'))->toContain('wanderer_turn_started');
});

test('an Emperor hand with no playable Location automatically mulligans until one turns up', function () {
    $state = startedGame();

    // House of Cryptids needs an adjacent Golem+Magic producer — never
    // true on a fresh startedGame() board (the one starter Location
    // that produces Golem, Golem sanctuary, is swapped out precisely
    // because its own mechanic would be flaky here — see startedGame()).
    $unplayable = 'house-of-cryptids';
    $state = $state->with([
        'locationHand' => array_fill(0, 5, $unplayable),
        'locationDeck' => [...array_fill(0, 10, $unplayable), 'field', ...array_fill(0, 10, $unplayable)],
        'locationDiscard' => [],
    ]);

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    expect($state->locationHand)->toContain('field')
        ->and(collect($events)->pluck('type'))->toContain('emperor_hand_mulliganed');
});

test('an Emperor hand that already has a playable Location never mulligans', function () {
    $state = startedGame();
    $state = $state->with(['locationHand' => ['field', 'field', 'field', 'field', 'field']]);

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    expect($state->locationHand)->toBe(['field', 'field', 'field', 'field', 'field'])
        ->and(collect($events)->pluck('type'))->not->toContain('emperor_hand_mulliganed');
});

test('a Wanderer cannot move onto an unbuilt space', function () {
    $state = startedGame();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // [1,0] (hub) has no neighbor at [5,5]; pick a direction with no built neighbor
    $direction = collect(Board::DIRECTIONS)->first(fn ($d) => ! array_key_exists(
        Board::key(Board::neighbor([1, 0], $d)), $state->board
    ));

    GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);
})->throws(InvalidMoveException::class, 'Wanderers must always be on a Location.');

test('moving consumes one action and only the active Wanderer may move', function () {
    $state = startedGame();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    $direction = collect(Board::DIRECTIONS)->first(fn ($d) => array_key_exists(
        Board::key(Board::neighbor([1, 0], $d)), $state->board
    ));

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2)
        ->and($events[0]['type'])->toBe('wanderer_moved');

    GameEngine::apply($state, 'wanderer_b', ['type' => 'move_wanderer', 'direction' => $direction]);
})->throws(InvalidMoveException::class, "It isn't your turn.");

test('ending every Wanderer turn advances the round', function () {
    $state = startedGame();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state] = endWandererTurn($state, 'wanderer_a');
    [$state] = endWandererTurn($state, 'wanderer_b');
    // A real shuffled deck can draw a Golem card (Fire storm/Roar/
    // Sacrifice of Possessions) that pauses the round on a forced
    // choice — resolve it the same way an affected Wanderer would, so
    // this test's own point (the round genuinely does advance) holds
    // regardless of which cards came up.
    $state = resolveAnyPendingGolemCardChoice($state);

    expect($state->round)->toBe(2)
        ->and($state->phase)->toBe('emperor');
});

test('the game finishes after round 8 with defeat (no Prophecy sources are wired up yet)', function () {
    $state = startedGame();

    for ($round = 1; $round <= 8; $round++) {
        [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
        foreach (RoleKeys::wanderers(2) as $role) {
            [$state] = endWandererTurn($state, $role);
        }
    }

    expect($state->phase)->toBe('finished')
        ->and($state->round)->toBe(8)
        ->and($state->outcome())->toBe('defeat');
});

test('outcome() thresholds match the confirmed design (12 = victory, 16 = elite)', function () {
    $state = startedGame()->with(['prophecy' => 0]);
    expect($state->outcome())->toBe('defeat');

    expect($state->with(['prophecy' => 11])->outcome())->toBe('defeat');
    expect($state->with(['prophecy' => 12])->outcome())->toBe('simple_victory');
    expect($state->with(['prophecy' => 15])->outcome())->toBe('simple_victory');
    expect($state->with(['prophecy' => 16])->outcome())->toBe('elite_victory');
});

// --- Relics: search / equip / drop / pickup ---

test('searching an empty-pile space is rejected outright, without spending the action', function () {
    $state = startedGame();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // Force the current cell's pile empty for a deterministic result.
    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    $board = $state->board;
    $board[$cellKey]['relics'] = [];
    $state = $state->with(['board' => $board]);
    $actionsBefore = $state->wanderers['wanderer_a']['actions_remaining'];

    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'search_location']))
        ->toThrow(InvalidMoveException::class, 'There are no face-down Relics left here to search for.');

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe($actionsBefore);
});

test('searching a non-empty pile moves a Relic into holding, unless it is an Event (trashed instead)', function () {
    $state = startedGame();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    $nonEventRelic = collect(RelicCatalog::all())->first(fn ($r) => ! $r->isEvent);
    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    $board = $state->board;
    $board[$cellKey]['relics'] = [$nonEventRelic->key];
    $state = $state->with(['board' => $board]);

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'search_location']);

    expect($state->wanderers['wanderer_a']['holding'])->toBe([$nonEventRelic->key])
        ->and($events[0]['payload']['trashed_as_event'])->toBeFalse();

    $eventRelic = collect(RelicCatalog::all())->first(fn ($r) => $r->isEvent);
    $board2 = $state->board;
    $board2[$cellKey]['relics'] = [$eventRelic->key];
    $state = $state->with(['board' => $board2, 'wanderers' => $state->wanderersWith('wanderer_a', ['holding' => []])]);
    $actionsBefore = $state->wanderers['wanderer_a']['actions_remaining'];

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'search_location']);

    // Finding an Event refunds the action that paid for the search —
    // confirmed with the designer 2026-11-14.
    expect($state->wanderers['wanderer_a']['holding'])->toBe([])
        ->and($events[0]['payload']['trashed_as_event'])->toBeTrue()
        ->and($state->wanderers['wanderer_a']['actions_remaining'])->toBe($actionsBefore);
});

test('equipping a held Relic into a matching slot works and rejects a mismatched slot', function () {
    $state = startedGame();
    $bodyRelic = collect(RelicCatalog::all())->first(fn ($r) => $r->slot === 'Body');
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['holding' => [$bodyRelic->key]])]);

    GameEngine::apply($state, 'wanderer_a', ['type' => 'equip_relic', 'relic_key' => $bodyRelic->key, 'slot' => 'mind']);
})->throws(InvalidMoveException::class, 'That Relic does not fit that slot.');

test('equipping displaces whatever was already in that slot onto the ground', function () {
    $state = startedGame();
    $bodyRelics = collect(RelicCatalog::all())->filter(fn ($r) => $r->slot === 'Body')->values();
    expect($bodyRelics->count())->toBeGreaterThanOrEqual(2);

    [$first, $second] = [$bodyRelics[0]->key, $bodyRelics[1]->key];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', [
        'holding' => [$first, $second],
        'equipped' => [...$state->wanderers['wanderer_a']['equipped'], 'body' => null],
    ])]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'equip_relic', 'relic_key' => $first, 'slot' => 'body']);
    expect($state->wanderers['wanderer_a']['equipped']['body'])->toBe($first);

    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'equip_relic', 'relic_key' => $second, 'slot' => 'body']);

    expect($state->wanderers['wanderer_a']['equipped']['body'])->toBe($second)
        ->and($state->board[$cellKey]['relics_face_up'])->toContain($first);
});

test('relic pickup/drop is not gated by whose turn it is', function () {
    $state = startedGame();
    $relic = collect(RelicCatalog::all())->first();
    $cellKey = Board::key($state->wanderers['wanderer_b']['cell']);
    $board = $state->board;
    $board[$cellKey]['relics_face_up'] = [$relic->key];
    $state = $state->with(['board' => $board]);

    // It's nobody's "turn" yet (still setup phase is over, but we're in
    // emperor phase) — pickup should still work for a Wanderer.
    [$state, $events] = GameEngine::apply($state, 'wanderer_b', ['type' => 'pickup_relic', 'relic_key' => $relic->key]);

    expect($state->wanderers['wanderer_b']['holding'])->toContain($relic->key)
        ->and($events[0]['type'])->toBe('relic_picked_up');
});

// --- Infrastructure ---

test('the Emperor places exactly 1 Infrastructure after a Wanderer\'s turn, then the next Wanderer goes', function () {
    $state = awaitingInfrastructure();

    expect($state->phase)->toBe('infrastructure')
        ->and($state->activeWandererRole())->toBe('wanderer_a');

    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'road', 'cell' => [1, 0]]);

    expect($state->infrastructurePool['road'])->toBe(9)
        ->and($state->infrastructurePlacedThisTurn)->toBe(1)
        ->and(fn () => GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'road', 'cell' => [0, 1]]))
        ->toThrow(InvalidMoveException::class, 'Already placed the maximum Infrastructure this turn.');

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'end_infrastructure_step']);

    expect($state->phase)->toBe('wanderer')
        ->and($state->activeWandererRole())->toBe('wanderer_b')
        ->and($state->infrastructurePlacedThisTurn)->toBe(0)
        ->and(collect($events)->pluck('type'))->toContain('wanderer_turn_started');
});

test('no Wanderer can act while the Emperor owes an end-of-turn placement', function () {
    $state = awaitingInfrastructure();

    foreach (RoleKeys::wanderers(2) as $role) {
        expect(fn () => GameEngine::apply($state, $role, ['type' => 'end_wanderer_turn']))
            ->toThrow(InvalidMoveException::class, "It isn't the wanderer phase.");
    }

    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'end_infrastructure_step']))
        ->toThrow(InvalidMoveException::class, "It isn't your turn.");
});

test('the Emperor cannot skip the end-of-turn placement while a token is available', function () {
    GameEngine::apply(awaitingInfrastructure(), 'emperor', ['type' => 'end_infrastructure_step']);
})->throws(InvalidMoveException::class, 'Place an Infrastructure token first.');

test('the end-of-turn placement is skipped when nothing in the pool can be placed', function (array $pool) {
    [$state] = GameEngine::apply(startedGame()->with(['golemSkipped' => true]), 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
    $board = array_map(fn (array $entry) => [...$entry, 'infrastructure' => ['monolith_shard']], $state->board);
    $state = $state->with(['board' => $board, 'infrastructurePool' => $pool]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'end_wanderer_turn']);

    expect($state->phase)->toBe('wanderer')
        ->and($state->activeWandererRole())->toBe('wanderer_b');
})->with([
    'empty pool' => [['monolith_shard' => 0, 'road' => 0, 'walls' => 0, 'fruit_tree' => 0]],
    'only Shards, every space has one' => [['monolith_shard' => 3, 'road' => 0, 'walls' => 0, 'fruit_tree' => 0]],
]);

/**
 * wanderer_a's turn, with harmless, known cards up next for the Golem.
 *
 * @param  list<string>  $cards  In the order the Golem plays them.
 */
function wandererTurnBeforeGolemCards(array $cards, int $round = 1): GameState
{
    [$state] = GameEngine::apply(startedGame(), 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
    $revealed = array_map(fn (string $key) => ['key' => $key, 'tapped' => false], array_reverse($cards));

    return $state->with(['round' => $round, 'golem' => $state->golemWith(['revealed' => $revealed])]);
}

test('the Golem plays at the end of each Wanderer\'s turn: 1 card, or 2 in rounds 5-8', function (int $round, int $expected) {
    $state = wandererTurnBeforeGolemCards(['penitence', 'penitence', 'penitence', 'penitence'], $round);

    foreach (RoleKeys::wanderers(2) as $role) {
        [$state, $events] = GameEngine::apply($state, $role, ['type' => 'end_wanderer_turn']);

        expect(collect($events)->where('type', 'golem_card_resolved'))->toHaveCount($expected)
            ->and($state->phase)->toBe('infrastructure');

        [$state] = GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'road', 'cell' => [1, 0]]);
        [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'end_infrastructure_step']);

        // Nothing more from the Golem, including at the end of the round.
        expect(collect($events)->pluck('type'))->not->toContain('golem_card_resolved');
    }

    expect($state->round)->toBe($round + 1);
})->with([[1, 1], [4, 1], [5, 2], [7, 2]]);

test('a choice forced by the Golem\'s end-of-turn card comes before the Emperor\'s placement', function () {
    $state = wandererTurnBeforeGolemCards(['sacrifice-of-possessions']);
    $equipped = [...$state->wanderers['wanderer_b']['equipped'], 'body' => 'quantum-robes'];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_b', ['equipped' => $equipped])]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'end_wanderer_turn']);

    expect($state->pendingGolemCardChoice)->not->toBeNull()
        ->and($state->phase)->toBe('wanderer');

    [$state] = GameEngine::apply($state, 'wanderer_b', ['type' => 'resolve_golem_card_choice', 'relic_key' => 'quantum-robes']);

    expect($state->pendingGolemCardChoice)->toBeNull()
        ->and($state->phase)->toBe('infrastructure')
        ->and($state->activeWandererRole())->toBe('wanderer_a')
        ->and($state->round)->toBe(1);
});

test('the Emperor places no Infrastructure in their own phase', function () {
    $state = startedGame();

    GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'road', 'cell' => [1, 0]]);
})->throws(InvalidMoveException::class, 'Already placed the maximum Infrastructure this turn.');

test('undo_infrastructure_placement reverts the placement and frees it up again', function () {
    $state = awaitingInfrastructure();
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'fruit_tree', 'cell' => [0, 1]]);

    [$state, $events] = GameEngine::apply($state, 'emperor', ['type' => 'undo_infrastructure_placement']);

    expect($state->board['0,1']['infrastructure'])->not->toContain('fruit_tree')
        ->and($state->infrastructurePool['fruit_tree'])->toBe(3)
        ->and($state->infrastructurePlacedThisTurn)->toBe(0)
        ->and(collect($events)->pluck('type'))->toContain('infrastructure_placement_undone');

    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'road', 'cell' => [1, 0]]);
    expect($state->infrastructurePlacedThisTurn)->toBe(1);
});

test('undo_infrastructure_placement with nothing to undo throws', function () {
    GameEngine::apply(awaitingInfrastructure(), 'emperor', ['type' => 'undo_infrastructure_placement']);
})->throws(InvalidMoveException::class, 'Nothing to undo this turn.');

test('undo_infrastructure_placement cannot reach into an earlier turn\'s placement', function () {
    [$state] = GameEngine::apply(startedGame()->with(['golemSkipped' => true]), 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
    [$state] = endWandererTurn($state, 'wanderer_a');
    [$state] = GameEngine::apply($state, 'wanderer_b', ['type' => 'end_wanderer_turn']);

    expect($state->infrastructurePlacedThisTurnLog)->toBe([]);

    GameEngine::apply($state, 'emperor', ['type' => 'undo_infrastructure_placement']);
})->throws(InvalidMoveException::class, 'Nothing to undo this turn.');

test('only 1 Monolith Shard may be placed per space', function () {
    $state = awaitingInfrastructure();
    $state = withInfrastructure($state, 'monolith_shard', [1, 0]);

    GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'monolith_shard', 'cell' => [1, 0]]);
})->throws(InvalidMoveException::class, 'Only 1 Monolith Shard per space.');

test('Walls cannot be placed on the Golem\'s own space', function () {
    $state = awaitingInfrastructure(); // Golem is at [1,0]

    GameEngine::apply($state, 'emperor', ['type' => 'place_infrastructure', 'infrastructure_type' => 'walls', 'cell' => [1, 0]]);
})->throws(InvalidMoveException::class, "Cannot wall the Golem's own space.");

test('moving FROM a Road space to another Road space is free, and it chains through consecutive Roads', function () {
    $state = startedGame();
    $state = withInfrastructure($state, 'road', [1, 0]);
    $state = withInfrastructure($state, 'road', [0, 1]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // The first move of a turn always costs its action, even starting
    // on a Road — has_moved_this_turn gates that, not the destination.
    $toRoad = Board::directionBetween([1, 0], [0, 1]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $toRoad]);
    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2)
        ->and($events[0]['payload']['free'])->toBeFalse();

    // Moving FROM the Road space back to the hub (also a Road) is free
    // — rules.md 2026-11-24: both the space being left AND the space
    // being entered must have a Road.
    $backToHub = Board::directionBetween([0, 1], [1, 0]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $backToHub]);

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2) // unchanged — free move
        ->and($events[0]['payload']['free'])->toBeTrue();
});

test('moving FROM a Road space to a space without a Road costs the normal action', function () {
    $state = startedGame();
    // Only the origin has a Road — the destination [0,1] doesn't.
    $state = withInfrastructure($state, 'road', [1, 0]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    $direction = Board::directionBetween([1, 0], [1, 1]);
    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);
    $actionsAfterFirstMove = $state->wanderers['wanderer_a']['actions_remaining'];

    $backToHub = Board::directionBetween([1, 1], [1, 0]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $backToHub]);

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe($actionsAfterFirstMove - 1)
        ->and($events[0]['payload']['free'])->toBeFalse();
});

test('starting a turn already on a Road still costs the first move its action', function () {
    $state = startedGame();
    $state = withInfrastructure($state, 'road', [1, 0]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // wanderer_a starts their turn already on [1,0], which now has a
    // Road. Designer's own justification for this rule change (pulled
    // via canticle:pull-changes): "allowing totally free traversal with
    // roads just trivializes movement, especially late game" — so the
    // very first move of a turn always costs its action now, even from
    // a Road space.
    $direction = Board::directionBetween([1, 0], [0, 0]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2)
        ->and($events[0]['payload']['free'])->toBeFalse();
});

test('a second move off a Road space is free even at 0 actions remaining, but only after the first move was paid for', function () {
    $state = startedGame();
    $state = withInfrastructure($state, 'road', [1, 0]);
    $state = withInfrastructure($state, 'road', [0, 1]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // First move: [1,0] (Road) -> [0,1] (Road). Costs 1 action — it's
    // this Wanderer's first move of the turn, full stop, regardless of
    // either space having a Road.
    $toRoad = Board::directionBetween([1, 0], [0, 1]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $toRoad]);
    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2)
        ->and($events[0]['payload']['free'])->toBeFalse();

    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['actions_remaining' => 0])]);

    // Second move: back from [0,1] (a Road, and has_moved_this_turn is
    // now true) — free even at 0 actions remaining.
    $backToHub = Board::directionBetween([0, 1], [1, 0]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $backToHub]);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([1, 0])
        ->and($state->wanderers['wanderer_a']['actions_remaining'])->toBe(0)
        ->and($events[0]['payload']['free'])->toBeTrue();
});

test('without ever having moved this turn, standing on a Road does not let a 0-action Wanderer move', function () {
    $state = startedGame();
    $state = withInfrastructure($state, 'road', [1, 0]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['actions_remaining' => 0])]);

    $direction = Board::directionBetween([1, 0], [0, 0]);

    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]))
        ->toThrow(InvalidMoveException::class, 'No actions remaining this turn.');
});

test('starting a turn on a Fruit tree space grants a bonus action; moving onto one mid-turn does not', function () {
    $state = startedGame();
    // Isolate this from the Golem phase's own randomness between
    // rounds (a card could otherwise force-move wanderer_a off the
    // Fruit tree space before the next round's assertion runs).
    $state = $state->with(['golemSkipped' => true]);
    $state = withInfrastructure($state, 'fruit_tree', [0, 1]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    // Moving onto the Fruit tree space mid-turn no longer grants
    // anything — the bonus is now tied to starting a turn there.
    $direction = Board::directionBetween([1, 0], [0, 1]);
    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);

    expect($state->wanderers['wanderer_a']['actions_remaining'])->toBe(2)
        ->and(collect($events)->pluck('type'))->not->toContain('fruit_tree_bonus_action');

    // Ending the turn here and starting the next round's turn on the
    // same Fruit tree space grants the bonus action.
    [$state] = endWandererTurn($state, 'wanderer_a');
    [$state] = endWandererTurn($state, 'wanderer_b');
    $state = resolveAnyPendingGolemCardChoice($state);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([0, 1])
        ->and($state->wanderers['wanderer_a']['actions_remaining'])->toBe(4); // 3 + 1 Fruit tree
});

test('Walls block the Golem\'s pathing', function () {
    $state = GameSetup::create(2);
    foreach (RoleKeys::wanderers(2) as $role) {
        [$state] = GameEngine::apply($state, $role, ['type' => 'choose_starting_cell', 'cell' => [0, 0]]);
    }
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'choose_golem_cell', 'cell' => [2, 0]]);
    $state = withInfrastructure($state, 'walls', [1, 0]);

    // [1,0] is the only hub connecting [2,0] to [0,0] in the starting
    // layout's direct line — walling it should sever that specific path
    // even though a longer route might still exist through [1,1]/[0,1].
    $direct = Board::distance([2, 0], [1, 0], $state->board, $state->wallKeys());
    expect($direct)->toBeNull();
});

test('pickup_relic only reaches the face-up pile, never the face-down one', function () {
    $state = startedGame();
    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    $board = $state->board;
    $board[$cellKey] = [...$board[$cellKey], 'relics' => ['burial-robes'], 'relics_face_up' => []];
    $state = $state->with(['board' => $board]);

    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'pickup_relic', 'relic_key' => 'burial-robes']))
        ->toThrow(InvalidMoveException::class, 'That Relic is not here.');
});

test('search_location only draws from the face-down pile, never the face-up one', function () {
    $state = startedGame();
    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    $board = $state->board;
    $board[$cellKey] = [...$board[$cellKey], 'relics' => ['last-rites'], 'relics_face_up' => ['burial-robes']];
    $state = $state->with(['board' => $board]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'search_location']);

    expect($state->wanderers['wanderer_a']['holding'])->toBe(['last-rites'])
        ->and($events[0]['payload']['found'])->toBe('last-rites')
        ->and($state->board[$cellKey]['relics_face_up'])->toBe(['burial-robes']);
});

test('dropping an equipped Relic puts it in the face-up pile, pickupable right away', function () {
    $state = startedGame();
    $cellKey = Board::key($state->wanderers['wanderer_a']['cell']);
    $equipped = [...$state->wanderers['wanderer_a']['equipped'], 'body' => 'last-rites'];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['equipped' => $equipped])]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'drop_relic', 'relic_key' => 'last-rites']);
    expect($state->board[$cellKey]['relics_face_up'])->toContain('last-rites');

    [$state] = GameEngine::apply($state, 'wanderer_b', ['type' => 'pickup_relic', 'relic_key' => 'last-rites']);
    expect($state->wanderers['wanderer_b']['holding'])->toContain('last-rites');
});
