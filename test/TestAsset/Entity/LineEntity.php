<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A row an AccountEntity owns in a list, like a candidate's job experiences (test/Hydrator/EntityHydratorNestedRowsTest.php).
 *
 * @ORM\Entity
 * @ORM\Table(name="lines")
 */
class LineEntity
{
    /** @ORM\Id @ORM\Column(type="integer") @ORM\GeneratedValue */
    private $id;

    /** @ORM\Column(type="string") */
    private $text;

    /** @ORM\ManyToOne(targetEntity="AccountEntity", inversedBy="lines") @ORM\JoinColumn(name="account_id") */
    private $account;

    public function getId()
    {
        return $this->id;
    }

    public function setId($id): void
    {
        $this->id = $id;
    }

    public function getText()
    {
        return $this->text;
    }

    public function setText($text): void
    {
        $this->text = $text;
    }

    public function getAccount()
    {
        return $this->account;
    }

    public function setAccount(?AccountEntity $account): void
    {
        $this->account = $account;
    }
}
