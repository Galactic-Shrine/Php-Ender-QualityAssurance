<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GalacticShrine\Ender\Authentication\Token\ExpiringHashedTokenProvider;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\Plugin\PluginManager;
use GalacticShrine\Ender\Plugin\Exception\PluginException;
use GalacticShrine\Ender\Security\Principal;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\TestPlugin;
use function GalacticShrine\Ender\Tests\Support\throws;

final class PluginAndTokensTest extends TestCase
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

    public function testBatchPluginActivationAndCascade(): void
    {
        $Log = new ArrayObject();
        $Manager = new PluginManager(new Container(), new EventDispatcher());
        $Manager->Register(TestPlugin('base', [], $Log));
        $Manager->Register(TestPlugin('tools', ['base'], $Log));
        $Manager->Register(TestPlugin('page', ['tools'], $Log));
        $Manager->Register(TestPlugin('unrelated', [], $Log));
        self::assertSame(['base', 'tools', 'page'], $Manager->ResolveActivationOrder(['page', 'tools']));
        self::assertSame([], $Manager->Enabled());
        $Manager->EnableMany(['page', 'unrelated']);
        self::assertSame(['base', 'tools', 'page', 'unrelated'], $Manager->Enabled());
        $Manager->DisableCascade('base');
        self::assertSame(['unrelated'], $Manager->Enabled());
        self::assertSame(['stop:page', 'stop:tools', 'stop:base'], array_slice($Log->getArrayCopy(), -3));
    }

    public function testEnableManyRollsBackOnlyNewPlugins(): void
    {
        $Log = new ArrayObject();
        $Manager = new PluginManager(new Container(), new EventDispatcher());
        $Manager->Register(TestPlugin('stable', [], $Log));
        $Manager->Register(TestPlugin('fresh', [], $Log));
        $Manager->Register(TestPlugin('broken', ['fresh'], $Log, true));
        $Manager->Enable('stable');
        throws(PluginException::class, static fn () => $Manager->EnableMany(['stable', 'broken']));
        self::assertSame(['stable'], $Manager->Enabled());
    }
}
