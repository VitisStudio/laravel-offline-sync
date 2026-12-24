<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** A rig on a pile, which reaches its project only through the pile, and whose table starts with no deleted_at. */
class Rig extends Model
{
    use HasUlids;
    use SoftDeletes;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['pile_id', 'name'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = ['name' => FieldPolicy::LastWriterWins];

    /** @var array<string, string> */
    protected array $syncGroups = ['project' => '(SELECT project_id FROM piles WHERE id = NEW.pile_id)'];
}
