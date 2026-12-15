<?php

// A user in the namespace the repository treats as personal data (api2's solcre/user package).
namespace Solcre\User\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(name="users")
 */
class UserEntity
{
    /** @ORM\Id @ORM\Column(type="integer") */
    public $id;

    /** @ORM\Column(type="string") */
    public $email;

    /** @ORM\Column(type="string") */
    public $password;
}
