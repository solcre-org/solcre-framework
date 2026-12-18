<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Solcre\SolcreFramework2\Common\BaseRepository;

class AllowingPostRepository extends BaseRepository
{
    protected function allowedAssociationSubFields(): array
    {
        return ['author' => ['role', 'password', 'referrer']];
    }
}
