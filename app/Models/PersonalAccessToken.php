<?php

namespace App\Models;

use App\Services\RegionResolver;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    // Forces every token lookup/write to hit routing_db, regardless of
    // which regional connection is currently "default" for the request.
    protected $connection = 'routing_db';

    /**
     * How often (in minutes) a token's `last_used_at` is allowed to be written.
     * Sanctum writes it on EVERY authenticated request, which is a database
     * UPDATE (plus a disk sync) per call; the dashboard alone makes ~10 calls.
     * Nothing in the app reads `last_used_at` for logic, so it only has to be
     * roughly right: updating it at most once per window is plenty.
     */
    private const LAST_USED_WRITE_EVERY_MINUTES = 5;

    /**
     * Skips Sanctum's per-request `last_used_at` write when the stored value is
     * still fresh. Every other save (creating a token, changing abilities,
     * revoking, ...) goes through untouched.
     */
    public function save(array $options = [])
    {
        if ($this->exists && count($this->getDirty()) === 1 && $this->isDirty('last_used_at')) {
            $stored = $this->getOriginal('last_used_at');

            if ($stored && $stored->gt(now()->subMinutes(self::LAST_USED_WRITE_EVERY_MINUTES))) {
                return true;
            }
        }

        return parent::save($options);
    }

    /**
     * Overrides Sanctum's default tokenable() relationship. By default,
     * Laravel's morphTo() instantiates the related model (User) using
     * WHATEVER connection is currently "default" for the app — which is
     * wrong here, since the actual User lives in whichever regional DB
     * (pgsql_us/eu/uk) is stored in this token's own `region` column.
     * This builds the relation manually against the correct connection
     * instead of letting morphTo() guess.
     */
    public function tokenable(): MorphTo
    {
        $instance = new $this->tokenable_type();

        if ($this->region) {
            $instance->setConnection(RegionResolver::connectionFor($this->region));
        }

        return $this->newMorphTo(
            $instance->newQuery(),
            $this,
            'tokenable_id',
            $instance->getKeyName(),
            'tokenable_type',
            'tokenable'
        );
    }
}
