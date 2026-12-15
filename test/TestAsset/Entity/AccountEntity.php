<?php

namespace SolcreFrameworkTest\TestAsset\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * An account with an owned profile and lines, and a main badge and a list of badges it shares with other accounts (test/Hydrator/EntityHydratorNestedRowsTest.php).
 *
 * @ORM\Entity
 * @ORM\Table(name="accounts")
 */
class AccountEntity
{
    /** @ORM\Id @ORM\Column(type="integer") @ORM\GeneratedValue */
    private $id;

    /** @ORM\Column(type="string") */
    private $email;

    /** @ORM\OneToOne(targetEntity="ProfileEntity", cascade={"persist"}) @ORM\JoinColumn(name="profile_id") */
    private $profile;

    /** @ORM\ManyToOne(targetEntity="BadgeEntity") @ORM\JoinColumn(name="main_badge_id") */
    private $mainBadge;

    /**
     * @ORM\ManyToMany(targetEntity="BadgeEntity", cascade={"persist"})
     * @ORM\JoinTable(name="accounts_badges")
     */
    private $badges;

    /** @ORM\OneToMany(targetEntity="LineEntity", mappedBy="account", cascade={"persist"}, orphanRemoval=true) */
    private $lines;

    public function __construct()
    {
        $this->badges = new ArrayCollection();
        $this->lines = new ArrayCollection();
    }

    public function getId()
    {
        return $this->id;
    }

    public function setId($id): void
    {
        $this->id = $id;
    }

    public function getEmail()
    {
        return $this->email;
    }

    public function setEmail($email): void
    {
        $this->email = $email;
    }

    public function getProfile()
    {
        return $this->profile;
    }

    public function setProfile(?ProfileEntity $profile): void
    {
        $this->profile = $profile;
    }

    public function getMainBadge()
    {
        return $this->mainBadge;
    }

    public function setMainBadge(?BadgeEntity $mainBadge): void
    {
        $this->mainBadge = $mainBadge;
    }

    public function getBadges(): Collection
    {
        return $this->badges;
    }

    public function addBadges(Collection $badges): void
    {
        foreach ($badges as $badge) {
            $this->badges->add($badge);
        }
    }

    public function removeBadges(Collection $badges): void
    {
        foreach ($badges as $badge) {
            $this->badges->removeElement($badge);
        }
    }

    public function getLines(): Collection
    {
        return $this->lines;
    }

    public function addLines(Collection $lines): void
    {
        // Leaves the line's account as given, like api2's BannerGroupEntity::addBanners.
        foreach ($lines as $line) {
            $this->lines->add($line);
        }
    }

    public function removeLines(Collection $lines): void
    {
        foreach ($lines as $line) {
            $this->lines->removeElement($line);
        }
    }
}
