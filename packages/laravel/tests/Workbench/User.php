<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A user of the tests and the test build, who carries the groups the resolver returns. */
class User extends Authenticatable
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $table = 'test_users';

    /** @var list<string> */
    protected $fillable = ['key', 'groups', 'api_token'];

    /** @var array<string, string> */
    protected $casts = ['groups' => 'array'];
}
