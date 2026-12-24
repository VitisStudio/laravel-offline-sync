<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use VitisStudio\OfflineSync\Attributes\SyncLoad;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\LoadStrategy;

/** A photo of a pile, which a client loads by its pile and which reaches its groups through the pile. */
#[SyncLoad(LoadStrategy::Partial, keys: ['pile_id'])]
class PilePhoto extends Model
{
    use HasUlids;
    use SoftDeletes;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['pile_id', 'caption'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'pile_id' => FieldPolicy::LastWriterWins,
        'caption' => FieldPolicy::LastWriterWins,
    ];

    /** @var array<string, string> */
    protected array $syncGroups = [
        'company' => '(SELECT company_id FROM piles WHERE id = NEW.pile_id)',
        'project' => '(SELECT project_id FROM piles WHERE id = NEW.pile_id)',
    ];
}
