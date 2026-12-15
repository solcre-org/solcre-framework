<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The profile an AccountEntity owns (test/Hydrator/EntityHydratorNestedRowsTest.php).
 *
 * @ORM\Entity
 * @ORM\Table(name="profiles")
 */
class ProfileEntity
{
    /** @ORM\Id @ORM\Column(type="integer") @ORM\GeneratedValue */
    private $id;

    /** @ORM\Column(type="string") */
    private $name;

    public function getId()
    {
        return $this->id;
    }

    public function setId($id): void
    {
        $this->id = $id;
    }

    public function getName()
    {
        return $this->name;
    }

    public function setName($name): void
    {
        $this->name = $name;
    }
}
