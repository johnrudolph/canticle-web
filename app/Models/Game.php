<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed>|null $state
 * @property list<string>|null $starting_location_keys
 * @property-read int|null $roles_count
 */
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'status',
        'wanderer_count',
        'golem_enabled',
        'exclude_advanced_locations',
        'emperor_picks_starting_locations',
        'starting_location_keys',
        'round',
        'phase',
        'state',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'golem_enabled' => 'boolean',
            'exclude_advanced_locations' => 'boolean',
            'emperor_picks_starting_locations' => 'boolean',
            'starting_location_keys' => 'array',
            'state' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<GameRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(GameRole::class);
    }

    /**
     * @return HasMany<GameEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(GameEvent::class);
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }
}
