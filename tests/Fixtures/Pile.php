<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use VitisStudio\OfflineSync\Attributes\SyncLoad;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\LoadStrategy;

#[SyncLoad(LoadStrategy::Instant)]
class Pile extends Model
{
    use HasUlids;
    use SoftDeletes;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['company_id', 'project_id', 'status', 'notes', 'hours'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'project_id' => FieldPolicy::LastWriterWins,
        'status' => FieldPolicy::LastWriterWins,
        'notes' => FieldPolicy::LastWriterWins,
        'hours' => FieldPolicy::Reject,
    ];

    /** @var array<string, string> */
    protected array $syncGroups = ['company' => 'company_id', 'project' => 'project_id'];
}
