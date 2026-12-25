<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use VitisStudio\OfflineSync\Tests\Workbench\User;

/** A user signed in with a token, as Sanctum's HasApiTokens reports it. */
class TokenUser extends User
{
    /******************************************/
    /* Methods */
    /******************************************/

    private ?AccessToken $token = null;

    public function withToken(?string $id): static
    {
        $this->token = $id === null ? null : (new AccessToken)->forceFill(['id' => $id]);

        return $this;
    }

    public function currentAccessToken(): ?AccessToken
    {
        return $this->token;
    }
}
