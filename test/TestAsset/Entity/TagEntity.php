<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entity whose id the caller assigns, written through BaseService (test/Service/BaseServiceBodyIdTest.php).
 *
 * @ORM\Entity
 * @ORM\Table(name="tags")
 */
class TagEntity
{
    /** @ORM\Id @ORM\Column(type="string") @ORM\GeneratedValue(strategy="NONE") */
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
