<?php
// test/Utility/StringsTest.php
// Tests that a password hash's salt cannot be recovered from the clock. Strings::bcryptPassword built the bcrypt salt
// from sha1(microtime()), so anyone who knew roughly when a password was set (a sign-up, a reset) could rebuild the
// salt by trying each microsecond and precompute hashes for it. The salt now comes from password_hash's CSPRNG.
// RELEVANT FILES: src/Utility/Strings.php

namespace SolcreFrameworkTest\Utility;

use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Utility\Strings;

class StringsTest extends TestCase
{
    public function testTheSaltIsNotTheClock(): void
    {
        $before = (int) floor(microtime(true) * 1000000);
        $hash = Strings::bcryptPassword('secret');
        $after = (int) ceil(microtime(true) * 1000000);

        $clockSalts = [];
        for ($usec = $before; $usec <= $after; $usec++) {
            $clock = sprintf('%.8F %d', ($usec % 1000000) / 1000000, intdiv($usec, 1000000));
            $clockSalts[substr(str_replace('+', '.', base64_encode(sha1($clock, true))), 0, 21)] = true;
        }

        // bcrypt keeps 22 salt characters, of which the last holds only 2 bits, so compare the first 21.
        self::assertArrayNotHasKey(substr($hash, 7, 21), $clockSalts);
    }

    public function testAHashStillVerifies(): void
    {
        $hash = Strings::bcryptPassword('secret', 11);

        self::assertStringStartsWith('$2y$11$', $hash);
        self::assertTrue(Strings::isBcryptPassword($hash));
        self::assertTrue(Strings::verifyBcryptPassword('secret', $hash));
        self::assertFalse(Strings::verifyBcryptPassword('other', $hash));
        self::assertNotSame($hash, Strings::bcryptPassword('secret', 11));
    }

    /** A hash keyed by a constant every reader of the source knows can be forged by anyone: no such helper is offered. */
    public function testNoHashIsKeyedByAPublicConstant(): void
    {
        self::assertFalse(method_exists(Strings::class, 'generateMd5Hash'));
        self::assertFalse(method_exists(Strings::class, 'validateMd5Hash'));
        self::assertFalse(\defined(Strings::class . '::VALIDATE_KEY'));
    }
}
