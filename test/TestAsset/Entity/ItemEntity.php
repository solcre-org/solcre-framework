<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity(repositoryClass="Solcre\SolcreFramework2\Common\BaseRepository")
 * @ORM\Table(name="items")
 */
class ItemEntity
{
    /** @ORM\Id @ORM\Column(type="integer") */
    public $id;

    /** @ORM\Column(type="string") */
    public $name;

    /** @ORM\Column(type="string") */
    public $description;

    /** @ORM\ManyToOne(targetEntity="GroupEntity", inversedBy="items") @ORM\JoinColumn(name="group_id") */
    public $category;
}
