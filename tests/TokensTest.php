<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Authentication\Token\ExpiringHashedTokenProvider;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\Security\Principal;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\throws;

final class TokensTest extends TestCase
{
    public function testExpiringHmacTokensHaveExplicitRevocation(): void
    {
        $Now = 3000;
        $Provider = new ExpiringHashedTokenProvider(str_repeat('s', 32), static function () use (&$Now): int { return $Now; });
        $Principal = new Principal(TestIds()->Generate(), ['ROLE_PLAYER']);
        $Token = $Provider->Issue($Principal, 30);
        self::assertSame(64, strlen($Token));
        self::assertSame($Principal, $Provider->Authenticate($Token));
        self::assertNull($Provider->Authenticate(str_repeat('0', 64)));
        $Now = 3030;
        self::assertNull($Provider->Authenticate($Token));
        $Other = $Provider->Issue($Principal, 90);
        $Provider->Revoke($Other);
        self::assertNull($Provider->Authenticate($Other));
        throws(InvalidArgumentException::class, static fn () => new ExpiringHashedTokenProvider('short'));
    }

}
