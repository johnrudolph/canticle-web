<?php

use App\Models\Game;
use App\Models\User;

test('creating a game seats the host in every role by default', function () {
    $host = User::factory()->create();

    $this->actingAs($host)
        ->post('/games', ['wanderer_count' => 3, 'golem_enabled' => true])
        ->assertRedirect();

    $game = Game::where('created_by_user_id', $host->id)->firstOrFail();

    expect($game->roles)->toHaveCount(5);
    expect($game->roles->every(fn ($role) => $role->user_id === $host->id))->toBeTrue();
});

test('the host can release a default role so another player can claim it', function () {
    $host = User::factory()->create();
    $friend = User::factory()->create();

    $this->actingAs($host)->post('/games', ['wanderer_count' => 2])->assertRedirect();
    $game = Game::where('created_by_user_id', $host->id)->firstOrFail();

    $this->actingAs($host)->post("/games/{$game->code}/roles/emperor/release")->assertRedirect();
    $this->actingAs($friend)->post("/games/{$game->code}/roles/emperor/claim")->assertRedirect();

    expect($game->roles()->where('role_key', 'emperor')->value('user_id'))->toBe($friend->id);
});
