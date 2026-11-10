<?php

declare(strict_types=1);

use GalacticShrine\Ender\Authentication\Password\PasswordAuthenticator;
use GalacticShrine\Ender\Authentication\Password\PasswordHasher;
use GalacticShrine\Ender\Authentication\User\InMemoryUserProvider;
use GalacticShrine\Ender\Authentication\User\UserAccount;
use GalacticShrine\Ender\Bridge\AuthenticationRateLimiter\RateLimitedPasswordAuthenticator;
use GalacticShrine\Ender\Bridge\HttpRateLimiter\RateLimitMiddleware;
use GalacticShrine\Ender\Bridge\SQLiteRateLimiter\SqliteAttemptStorage;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\RateLimiter\RateLimiter;
use GalacticShrine\Ender\RateLimiter\Storage\InMemoryAttemptStorage;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\TextManager\TextManager;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class RateLimiterTest extends TestCase
{
    public function testWindowBlocksAndResetsAtDeadline(): void
    {
        $Now = 100;
        $Limiter = new RateLimiter(new InMemoryAttemptStorage(), static function () use (&$Now): int { return $Now; });
        self::assertSame(1, $Limiter->Attempt('scope:1', 2, 10)->Remaining);
        self::assertSame(0, $Limiter->Attempt('scope:1', 2, 10)->Remaining);
        $Denied = $Limiter->Attempt('scope:1', 2, 10);
        self::assertFalse($Denied->Allowed);
        self::assertSame(10, $Denied->RetryAfter);
        $Now = 109;
        self::assertSame(1, $Limiter->Attempt('scope:1', 2, 10)->RetryAfter);
        $Now = 110;
        self::assertTrue($Limiter->Attempt('scope:1', 2, 10)->Allowed);
        self::assertSame(1, $Limiter->Attempt('scope:2', 2, 10)->Remaining);
    }

    public function testResetAndBadInputsAreHandled(): void
    {
        $Limiter = new RateLimiter(new InMemoryAttemptStorage());
        $Limiter->Attempt('key', 1, 60);
        self::assertFalse($Limiter->Attempt('key', 1, 60)->Allowed);
        $Limiter->Reset('key');
        self::assertTrue($Limiter->Attempt('key', 1, 60)->Allowed);
        foreach ([['', 1, 1], ['key', 0, 1], ['key', 1, 0]] as [$Key, $Limit, $Window]) {
            try { $Limiter->Attempt($Key, $Limit, $Window); self::fail('Invalid quota accepted.'); }
            catch (InvalidArgumentException) {}
        }
    }

    public function testInvalidPasswordAttemptsAreThrottledWithoutAccountDiscovery(): void
    {
        $Hash = new PasswordHasher();
        $Users = new InMemoryUserProvider();
        $Users->Set(new UserAccount(TestIds()->Generate(), 'alice', $Hash->Hash('correct'), ['ROLE_USER']));
        $Now = 1000;
        $Limiter = new RateLimiter(new InMemoryAttemptStorage(), static function () use (&$Now): int { return $Now; });
        $Guard = new RateLimitedPasswordAuthenticator(new PasswordAuthenticator($Users, $Hash), $Limiter,
            'test-secret-for-hmac-that-is-long-enough', AccountLimit: 2, SourceLimit: 4, WindowSeconds: 30);
        self::assertNull($Guard->Authenticate('alice', 'wrong', '127.0.0.1')->Principal);
        self::assertNull($Guard->Authenticate('alice', 'wrong', '127.0.0.1')->Principal);
        $Blocked = $Guard->Authenticate('alice', 'correct', '127.0.0.1');
        self::assertTrue($Blocked->Throttled);
        self::assertSame(30, $Blocked->RetryAfter);
        self::assertNull($Guard->Authenticate('unknown', 'guess', '127.0.0.1')->Principal);
        $Now += 30;
        self::assertNotNull($Guard->Authenticate('alice', 'correct', '127.0.0.1')->Principal);
    }

    public function testSuccessfulLoginResetsAccountButNotSourceBucket(): void
    {
        $Hash = new PasswordHasher();
        $Users = new InMemoryUserProvider();
        $Users->Set(new UserAccount(TestIds()->Generate(), 'alice', $Hash->Hash('correct')));
        $Limiter = new RateLimiter(new InMemoryAttemptStorage());
        $Guard = new RateLimitedPasswordAuthenticator(new PasswordAuthenticator($Users, $Hash), $Limiter,
            'test-secret-for-hmac-that-is-long-enough', AccountLimit: 3, SourceLimit: 2);
        self::assertNotNull($Guard->Authenticate('alice', 'correct', 'source')->Principal);
        self::assertNull($Guard->Authenticate('alice', 'wrong', 'source')->Principal);
        self::assertTrue($Guard->Authenticate('alice', 'correct', 'source')->Throttled);
        // Account attempts were reset on success, but the client-source budget was not.
        self::assertNotNull($Guard->Authenticate('alice', 'correct', 'another-source')->Principal);
    }

    public function testGenericHttpLimiterProduces429AndSafeHeaders(): void
    {
        $Router = new Router();
        $Router->Add(['GET'], '/quota', static fn (): Response => new Response('ok'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new RateLimitMiddleware(new RateLimiter(new InMemoryAttemptStorage()),
            static fn (Request $Request): string => 'trusted:global', 1, 60));
        self::assertSame(200, $Kernel->Handle(new Request('GET', '/quota'))->StatusCode);
        $Denied = $Kernel->Handle(new Request('GET', '/quota'));
        self::assertSame(429, $Denied->StatusCode);
        self::assertSame('no-store', $Denied->Header('cache-control'));
        self::assertTrue((int) $Denied->Header('retry-after') >= 1);
    }

    public function testHttpRateLimitingMessageUsesTranslationContract(): void
    {
        $Translations = new TextManager('en');
        $Translations->addText('fr', 'ender.rate_limiter.too_many_requests', 'Trop de requêtes.', 'security');
        $Router = new Router();
        $Router->Add(['GET'], '/quota', static fn (): Response => new Response('ok'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new RateLimitMiddleware(new RateLimiter(new InMemoryAttemptStorage()),
            static fn (Request $Request): string => 'trusted:global', 1, 60, $Translations, 'fr'));
        $Kernel->Handle(new Request('GET', '/quota'));
        self::assertSame('Trop de requêtes.', $Kernel->Handle(new Request('GET', '/quota'))->Content);
    }

    public function testFrameworkRegistersDevelopmentRateLimiter(): void
    {
        $Runtime = \GalacticShrine\Ender\FrameworkBundle\FrameworkFactory::Create(sys_get_temp_dir(), false);
        try {
            self::assertTrue($Runtime->Services()->Get(RateLimiter::class) instanceof RateLimiter);
        } finally { $Runtime->Terminate(); }
    }

    public function testSqliteQuotaIsAtomicAcrossIndependentStores(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite is not installed'); }
        withTmp(static function (string $Directory): void {
            $Path = $Directory . '/limits.db';
            $A = new PDO('sqlite:' . $Path);
            $B = new PDO('sqlite:' . $Path);
            $LimiterA = new RateLimiter(new SqliteAttemptStorage($A), static fn (): int => 100);
            $LimiterB = new RateLimiter(new SqliteAttemptStorage($B), static fn (): int => 100);
            self::assertTrue($LimiterA->Attempt('shared', 2, 30)->Allowed);
            self::assertTrue($LimiterB->Attempt('shared', 2, 30)->Allowed);
            self::assertFalse($LimiterA->Attempt('shared', 2, 30)->Allowed);
            self::assertSame(30, $LimiterB->Attempt('shared', 2, 30)->RetryAfter);
            unset($LimiterA, $LimiterB, $A, $B);
        });
    }
}
