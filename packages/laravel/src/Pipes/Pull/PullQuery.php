<?php

namespace VitisStudio\OfflineSync\Pipes\Pull;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What a pull pipe receives: the query that loads one model's rows for a user. A pipe narrows
 * the query, such as `$pull->query->where('owner_id', $pull->user->getAuthIdentifier())`, and
 * returns `$next($pull)`. A row the query no longer finds reaches the client as deleted.
 */
final readonly class PullQuery
{
    /**
     * @param  class-string<Model>  $model
     * @param  Builder<Model>  $query
     */
    public function __construct(
        public Authenticatable $user,
        public string $model,
        public Builder $query,
    ) {}
}
