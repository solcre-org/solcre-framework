<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity(repositoryClass="Solcre\SolcreFramework2\Common\BaseRepository")
 * @ORM\Table(name="groups_")
 */
class GroupEntity
{
    /** @ORM\Id @ORM\Column(type="integer") */
    public $id;

    /** @ORM\Column(type="string") */
    public $name;

    /** @ORM\Column(type="string", name="secret_code") */
    public $secretCode;

    /** @ORM\OneToMany(targetEntity="ItemEntity", mappedBy="category") */
    public $items;

    /** @ORM\ManyToOne(targetEntity="Solcre\User\Entity\UserEntity") @ORM\JoinColumn(name="owner_id") */
    public $owner;
}
