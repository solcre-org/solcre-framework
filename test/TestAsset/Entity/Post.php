<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;
use Solcre\SolcreFramework2\Common\BaseRepository;

#[ORM\Entity(repositoryClass: BaseRepository::class)]
#[ORM\Table(name: 'posts')]
class Post
{
    #[ORM\Id, ORM\Column(type: 'integer'), ORM\GeneratedValue]
    public $id;

    #[ORM\Column(type: 'string')]
    public $title;

    #[ORM\Column(type: 'string', nullable: true)]
    public $subtitle;

    #[ORM\Column(type: 'string', nullable: true)]
    public $accessToken;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    public $author;
}
