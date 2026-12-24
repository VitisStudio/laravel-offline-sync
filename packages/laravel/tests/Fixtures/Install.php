<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** A Syncable model that the tests leave out of config('offline-sync.models'). */
class Install extends Model
{
    use HasUlids;
    use Syncable;

    /******************************************/
    /* Configuration */
    /******************************************/

    /** @var list<string> */
    protected $fillable = ['company_id', 'name'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'name' => FieldPolicy::LastWriterWins,
    ];

    /******************************************/
    /* Methods */
    /******************************************/

    /** @return list<string> */
    public function syncGroups(): array
    {
        return ["company:{$this->company_id}"];
    }
}
