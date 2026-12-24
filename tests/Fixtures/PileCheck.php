<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** A check of a pile, which has no deleted_at, so a delete removes its row for good. */
class PileCheck extends Model
{
    use HasUlids;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['pile_id', 'result'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'pile_id' => FieldPolicy::LastWriterWins,
        'result' => FieldPolicy::LastWriterWins,
    ];

    /** @var array<string, string> */
    protected array $syncGroups = [
        'company' => '(SELECT company_id FROM piles WHERE id = NEW.pile_id)',
        'project' => '(SELECT project_id FROM piles WHERE id = NEW.pile_id)',
    ];
}
