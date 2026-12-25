<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A stand-in for a Sanctum personal access token: a model with a key. */
class AccessToken extends Model
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $keyType = 'string';

    public $incrementing = false;
}
