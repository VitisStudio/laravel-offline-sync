<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** A crew's job, with an integer key as an app's own tables have, so devices mint its new ids. */
class CrewJob extends Model
{
    use SoftDeletes;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['company_id', 'name'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'company_id' => FieldPolicy::LastWriterWins,
        'name' => FieldPolicy::LastWriterWins,
    ];

    /** @var array<string, string> */
    protected array $syncGroups = [
        'company' => 'company_id',
    ];
}
