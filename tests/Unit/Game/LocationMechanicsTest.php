<?php

use App\Game\Board;
use App\Game\GameEngine;
use App\Game\InvalidMoveException;

// startedGame() (GameEngineTest.php) is declared in a sibling file,
// loaded in the same run. It puts both Wanderers and the Golem on the
// hub cell [1, 0], adjacent to all 5 other starting cells, and swaps
// out any randomly-dealt Catacombs/Beds of poison for a neutral
// Location so ordinary movement in other tests stays deterministic.

test('Medicinal herb garden heals 5 when a Wanderer ends their turn there', function () {
    $state = startedGame()->with(['golemSkipped' => true]); // isolate from the Golem's own end-of-turn card
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'medicinal-herb-garden'];
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['hp' => 5])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state, $events] = endWandererTurn($state, 'wanderer_a');

    expect($state->wanderers['wanderer_a']['hp'])->toBe(10)
        ->and(collect($events)->pluck('type'))->toContain('wanderer_healed');
});

test('Medicinal herb garden does not heal a Wanderer who ends their turn elsewhere', function () {
    $state = startedGame()->with(['golemSkipped' => true]); // isolate from the Golem's own end-of-turn card
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'artists-hovel'];
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['hp' => 5])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state] = endWandererTurn($state, 'wanderer_a');

    expect($state->wanderers['wanderer_a']['hp'])->toBe(5);
});

test('Beds of poison deals 5 damage to any Wanderer entering it, even passing through', function () {
    $state = startedGame();
    $board = $state->board;
    $board['2,0'] = [...$board['2,0'], 'location_key' => 'beds-of-poison'];
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['hp' => 15])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state, $events] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => 'NE']);

    expect($state->wanderers['wanderer_a']['hp'])->toBe(10)
        ->and(collect($events)->pluck('type'))->toContain('wanderer_damaged');
});

test('Catacombs can only be entered by a Wanderer who has been exhausted before', function () {
    $state = startedGame();
    $board = $state->board;
    $board['2,0'] = [...$board['2,0'], 'location_key' => 'catacombs'];
    $state = $state->with(['board' => $board]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => 'NE']))
        ->toThrow(InvalidMoveException::class, 'Catacombs');

    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['was_ever_exhausted' => true])]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => 'NE']);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([2, 0]);
});

test('Guide rope does not bring an ineligible Ally into Catacombs, but still brings an eligible one', function () {
    $state = startedGame();
    $board = $state->board;
    $board['2,0'] = [...$board['2,0'], 'location_key' => 'catacombs'];
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', [
        'was_ever_exhausted' => true,
        'equipped' => [...$state->wanderers['wanderer_a']['equipped'], 'hand_left' => 'guide-rope'],
    ])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => 'NE']);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([2, 0])
        ->and($state->wanderers['wanderer_b']['cell'])->toBe([1, 0]); // left behind — never exhausted

    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['cell' => [1, 0]])]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_b', ['was_ever_exhausted' => true])]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => 'NE']);

    expect($state->wanderers['wanderer_b']['cell'])->toBe([2, 0]);
});

test('Quantum robes (swap with Ally) is a no-op if either Wanderer would end up in Catacombs without eligibility', function () {
    $state = startedGame();
    $board = $state->board;
    $board['2,0'] = [...$board['2,0'], 'location_key' => 'catacombs'];
    $state = $state->with(['board' => $board]);
    $equipped = [...$state->wanderers['wanderer_a']['equipped'], 'hand_left' => 'quantum-robes'];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['equipped' => $equipped])]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_b', ['cell' => [2, 0]])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'use_relic', 'relic_key' => 'quantum-robes', 'target_role' => 'wanderer_b']);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([1, 0])
        ->and($state->wanderers['wanderer_b']['cell'])->toBe([2, 0]);
});

test('Teleportation stone will not place an Ally in Catacombs without eligibility', function () {
    $state = startedGame();
    $board = $state->board;
    $board['2,0'] = [...$board['2,0'], 'location_key' => 'catacombs', 'infrastructure' => ['monolith_shard']];
    $state = $state->with(['board' => $board]);
    $equipped = [...$state->wanderers['wanderer_a']['equipped'], 'hand_left' => 'teleportation-stone'];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['equipped' => $equipped])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    [$state] = GameEngine::apply($state, 'wanderer_a', [
        'type' => 'use_relic', 'relic_key' => 'teleportation-stone', 'target_role' => 'wanderer_b', 'cell' => [2, 0],
    ]);

    expect($state->wanderers['wanderer_b']['cell'])->toBe([1, 0]);
});

test('Reaching 0 Health for real sets was_ever_exhausted; Cabalist wraps\' save does not', function () {
    $state = startedGame();

    $reflection = new ReflectionMethod(GameEngine::class, 'applyDamage');
    $reflection->setAccessible(true);

    $plain = $reflection->invoke(null, $state, 'wanderer_a', 20)[0];
    expect($plain->wanderers['wanderer_a']['was_ever_exhausted'])->toBeTrue();

    $equipped = [...$state->wanderers['wanderer_b']['equipped'], 'body' => 'cabalist-wraps'];
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_b', ['equipped' => $equipped])]);
    $saved = $reflection->invoke(null, $state, 'wanderer_b', 20)[0];
    expect($saved->wanderers['wanderer_b']['was_ever_exhausted'])->toBeFalse();
});

test('Scriptorium blocks entry unless it has 3 Monolith Shards adjacent', function () {
    // rules.md 2026-11-24 revision: previously a one-time "move all
    // Shards to the Emperor's pool when built" effect; now an ongoing
    // entry restriction instead.
    $state = startedGame();
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'scriptorium'];
    foreach (array_map(Board::key(...), Board::occupiedNeighbors([1, 0], $board)) as $i => $key) {
        $board[$key] = [...$board[$key], 'infrastructure' => $i < 2 ? ['monolith_shard'] : []];
    }
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['cell' => [0, 1]])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    $direction = Board::directionBetween([0, 1], [1, 0]);

    // Confirmed in playtest: this used to throw the Catacombs message
    // verbatim regardless of which entry restriction actually fired —
    // entryBlocked() was a shared boolean for 2 unrelated rules, but
    // moveWanderer() only ever threw the Catacombs copy.
    expect(fn () => GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]))
        ->toThrow(InvalidMoveException::class, 'Scriptorium');
});

test('Scriptorium allows entry once it has 3 Monolith Shards adjacent', function () {
    $state = startedGame();
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'scriptorium'];
    $neighborKeys = array_map(Board::key(...), Board::occupiedNeighbors([1, 0], $board));
    foreach (array_slice($neighborKeys, 0, 3) as $key) {
        $board[$key] = [...$board[$key], 'infrastructure' => ['monolith_shard']];
    }
    $state = $state->with(['board' => $board]);
    $state = $state->with(['wanderers' => $state->wanderersWith('wanderer_a', ['cell' => [0, 1]])]);
    [$state] = GameEngine::apply($state, 'emperor', ['type' => 'end_emperor_phase', 'discard' => []]);

    $direction = Board::directionBetween([0, 1], [1, 0]);
    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'move_wanderer', 'direction' => $direction]);

    expect($state->wanderers['wanderer_a']['cell'])->toBe([1, 0]);
});

test('Defenders\' Guild tucks an attack Golem card that dealt 0 damage, and keeps every one', function () {
    $state = startedGame();
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'defenders-guild'];
    $state = $state->with(['board' => $board]);

    $reflection = new ReflectionMethod(GameEngine::class, 'maybeTuckAtDefendersGuild');
    $reflection->setAccessible(true);
    $hpBefore = array_map(fn (array $w) => $w['hp'], $state->wanderers);

    // Every play path discards the card before resolving it.
    $discard = fn ($state, string $key) => $state->with(['golem' => $state->golemWith(['discard_pile' => [...$state->golem['discard_pile'], $key]])]);

    [$state, $events] = $reflection->invoke(null, $discard($state, 'charge'), 'charge', $hpBefore);
    expect($state->board['1,0']['tucked'])->toBe(['charge'])
        ->and($state->golem['discard_pile'])->not->toContain('charge')
        ->and(collect($events)->pluck('type'))->toContain('golem_card_tucked');

    foreach (['lurch', 'pound'] as $cardKey) {
        [$state] = $reflection->invoke(null, $discard($state, $cardKey), $cardKey, $hpBefore);
    }
    expect($state->board['1,0']['tucked'])->toHaveCount(3);

    [$state, $events] = $reflection->invoke(null, $discard($state, 'fire-storm'), 'fire-storm', $hpBefore);
    expect($state->board['1,0']['tucked'])->toBe(['charge', 'lurch', 'pound', 'fire-storm'])
        ->and($state->prophecy)->toBe(0)
        ->and(collect($events)->pluck('type')->all())->toBe(['golem_card_tucked']);
});

test('Defenders\' Guild never tucks a second copy of a card that is already tucked', function () {
    $state = startedGame();
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'defenders-guild'];
    $state = $state->with(['board' => $board]);
    $state = $state->with(['golem' => $state->golemWith(['discard_pile' => ['fire-storm']])]);

    $reflection = new ReflectionMethod(GameEngine::class, 'maybeTuckAtDefendersGuild');
    $reflection->setAccessible(true);
    $hpBefore = array_map(fn (array $w) => $w['hp'], $state->wanderers);

    // A doubled card resolves twice from one physical copy.
    [$state] = $reflection->invoke(null, $state, 'fire-storm', $hpBefore);
    [$state, $events] = $reflection->invoke(null, $state, 'fire-storm', $hpBefore);

    expect($state->board['1,0']['tucked'])->toBe(['fire-storm'])
        ->and($state->golem['discard_pile'])->toBe([])
        ->and($events)->toBe([]);
});

test('Defenders\' Guild does not tuck an attack card that actually dealt damage', function () {
    $state = startedGame();
    $board = $state->board;
    $board['1,0'] = [...$board['1,0'], 'location_key' => 'defenders-guild'];
    $state = $state->with(['board' => $board]);

    $reflection = new ReflectionMethod(GameEngine::class, 'maybeTuckAtDefendersGuild');
    $reflection->setAccessible(true);
    $hpBefore = array_map(fn (array $w) => $w['hp'] + 1, $state->wanderers);

    [$state, $events] = $reflection->invoke(null, $state, 'charge', $hpBefore);

    expect($state->board['1,0']['tucked'])->toBe([])
        ->and($events)->toBe([]);
});

test('a Burn slot choice can still be answered while a Golem card choice is pending', function () {
    $state = startedGame();
    $state = $state->with([
        'pendingStatusTokenChoices' => [['role' => 'wanderer_a', 'token' => 'burn_token']],
        'pendingGolemCardChoice' => ['type' => 'trash_relic', 'card_key' => 'fire-storm', 'awaiting' => ['wanderer_b'], 'remaining_cards' => 0],
    ]);
    $slot = (string) array_search(null, $state->wanderers['wanderer_a']['equipped'], true);

    [$state] = GameEngine::apply($state, 'wanderer_a', ['type' => 'resolve_status_token_choice', 'slot' => $slot]);

    expect($state->pendingStatusTokenChoices)->toBe([])
        ->and($state->pendingGolemCardChoice)->not->toBeNull();
});
