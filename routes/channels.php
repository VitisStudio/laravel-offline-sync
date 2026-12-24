<?php

use Illuminate\Support\Facades\Broadcast;
use VitisStudio\OfflineSync\Events\SyncChanged;

Broadcast::channel(SyncChanged::channel('{id}'), fn ($user, string $id) => (string) $user->getAuthIdentifier() === $id);
