<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;
use Solcre\SolcreFramework2\Common\BaseRepository;

#[ORM\Entity(repositoryClass: BaseRepository::class)]
#[ORM\Table(name: 'accounts')]
class Account
{
    #[ORM\Id, ORM\Column(type: 'integer'), ORM\GeneratedValue]
    public $id;

    #[ORM\Column(type: 'string')]
    public $email;

    #[ORM\Column(type: 'string')]
    public $role = 'user';

    #[ORM\Column(type: 'string')]
    public $password;

    #[ORM\Column(type: 'string', nullable: true)]
    public $recoveryToken;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    public $referrer;
}
