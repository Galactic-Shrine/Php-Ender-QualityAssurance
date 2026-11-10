<?php

declare(strict_types=1);

use GalacticShrine\Ender\Csrf\CsrfTokenManager;
use GalacticShrine\Ender\HttpFoundation\Cookie;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Session\Session;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\FileSessionStorage;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use GalacticShrine\Ender\Bridge\HttpSession\SessionMiddleware;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class SessionAndCsrfTest extends TestCase
{
    public function testSessionRotationRejectsFixationAndPreservesData(): void
    {
        $Store = new InMemorySessionStorage();
        $Manager = new SessionManager($Store);
        $Session = $Manager->Start('attacker-chosen-id');
        self::assertSame(64, strlen($Session->Id()));
        self::assertFalse($Session->Id() === 'attacker-chosen-id');
        $Session->Set('name', 'James');
        $Manager->Save($Session);
        $OldId = $Session->Id();
        $Manager->Regenerate($Session);
        self::assertFalse($OldId === $Session->Id());
        self::assertNull($Store->Read($OldId));
        $Manager->Save($Session);
        self::assertSame('James', $Manager->Start($Session->Id())->Get('name'));
    }

    public function testSessionExpiryAndInvalidation(): void
    {
        $Now = 1000;
        $Clock = static function () use (&$Now): int { return $Now; };
        $Manager = new SessionManager(new InMemorySessionStorage(), 10, Clock: $Clock);
        $Session = $Manager->Start();
        $Session->Set('x', 1);
        $Manager->Save($Session);
        $Id = $Session->Id();
        $Now = 1010;
        self::assertTrue($Manager->Start($Id)->IsNew());
        $Current = $Manager->Start();
        $Current->Set('x', 'user');
        $Manager->Save($Current);
        $OldId = $Current->Id();
        $Manager->Invalidate($Current);
        self::assertFalse($OldId === $Current->Id());
        self::assertNull($Current->Get('x'));
    }

    public function testFileSessionsPersistAcrossManagersWithoutPhpObjectSerialization(): void
    {
        withTmp(static function (string $Directory): void {
            $Store = new FileSessionStorage($Directory . '/session');
            $Manager = new SessionManager($Store);
            $Session = $Manager->Start();
            $Session->Set('profile', ['locale' => 'fr', 'age' => 30]);
            $Manager->Save($Session);
            $Retrieved = (new SessionManager(new FileSessionStorage($Directory . '/session')))->Start($Session->Id());
            self::assertSame(['locale' => 'fr', 'age' => 30], $Retrieved->Get('profile'));
            $Manager->Invalidate($Session);
            self::assertTrue((new SessionManager($Store))->Start($Retrieved->Id())->IsNew());
        });
    }

    public function testSessionCookieDefaultsEnforceHostPrefixAndCookieSafety(): void
    {
        $Cookie = new Cookie('__Host-ender_session', 'x;y', MaxAge: 600);
        $Header = $Cookie->ToHeaderValue();
        self::assertTrue(str_contains($Header, '__Host-ender_session=x%3By'));
        self::assertTrue(str_contains($Header, 'Secure'));
        self::assertTrue(str_contains($Header, 'HttpOnly'));
        self::assertTrue(str_contains($Header, 'SameSite=Lax'));
        $this->ExpectCookieFailure(static fn () => new Cookie('evil\r\nValue', 'x'));
        $this->ExpectCookieFailure(static fn () => new Cookie('__Host-test', 'x', Secure: false));
        $this->ExpectCookieFailure(static fn () => new Cookie('test', 'x', Secure: false, SameSite: 'None'));
    }

    public function testMultipleCookiesAndImmutableRequestAttributes(): void
    {
        $Response = (new Response('body'))->WithCookie(new Cookie('one', '1'))
            ->WithCookie(new Cookie('two', '2'));
        self::assertSame(2, count($Response->Cookies));
        self::assertSame(2, count($Response->WithCookie(new Cookie('one', '3'))->WithCookie(new Cookie('two', '2'))->Cookies));
        $Request = new Request('GET', '/', ['cookie' => 'hello=world%20wide; other=two']);
        self::assertSame('world wide', $Request->Cookie('hello'));
        $Changed = $Request->WithAttribute('account', 42);
        self::assertNull($Request->Attribute('account'));
        self::assertSame(42, $Changed->Attribute('account'));
    }

    public function testSessionMiddlewarePersistsAcrossHttpRequests(): void
    {
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Router = new Router();
        $Router->Add(['GET'], '/counter', static function (Request $Request): Response {
            $Session = $Request->Attribute(Session::class);
            $Session->Set('visits', $Session->Get('visits', 0) + 1);
            return new Response((string) $Session->Get('visits'));
        });
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $First = $Kernel->Handle(new Request('GET', '/counter'));
        self::assertSame('1', $First->Content);
        $Id = $First->Cookies[0]->Value;
        $Second = $Kernel->Handle(new Request('GET', '/counter', ['cookie' => '__Host-ender_session=' . $Id]));
        self::assertSame('2', $Second->Content);
        self::assertSame($Id, $Second->Cookies[0]->Value);
    }

    public function testCsrfTokensArePurposeBoundExpiringAndSingleUse(): void
    {
        $Now = 1000;
        $Clock = static function () use (&$Now): int { return $Now; };
        $Tokens = new CsrfTokenManager(5, $Clock);
        $Session = new Session(bin2hex(random_bytes(32)));
        $Token = $Tokens->Generate($Session, 'POST:/profile');
        self::assertSame(64, strlen($Token));
        self::assertFalse($Tokens->IsValid($Session, 'POST:/billing', $Token));
        self::assertTrue($Tokens->Consume($Session, 'POST:/profile', $Token));
        self::assertFalse($Tokens->Consume($Session, 'POST:/profile', $Token));
        $Next = $Tokens->Generate($Session, 'POST:/profile');
        $Now = 1005;
        self::assertFalse($Tokens->IsValid($Session, 'POST:/profile', $Next));
    }

    public function testSessionRejectsObjectsResourcesAndNonFiniteNumbers(): void
    {
        $Session = new Session(bin2hex(random_bytes(32)));
        foreach ([new \stdClass(), INF, NAN] as $Unsupported) {
            try { $Session->Set('unsafe', $Unsupported); self::fail('Expected invalid data.'); }
            catch (\InvalidArgumentException) {}
        }
        self::assertFalse($Session->Has('unsafe'));
    }

    public function testCustomSessionIdSchemeCanBeProvidedWithoutGsIdDependency(): void
    {
        $Storage = new InMemorySessionStorage();
        $Counter = 0;
        $Generator = static function () use (&$Counter): string { return 'example-' . ++$Counter; };
        $Validator = static fn (string $Id): bool => str_starts_with($Id, 'example-');
        $Manager = new SessionManager($Storage, GenerateId: $Generator, ValidateId: $Validator);
        $Session = $Manager->Start();
        self::assertSame('example-1', $Session->Id());
        $Manager->Save($Session);
        self::assertFalse($Manager->Start($Session->Id())->IsNew());
    }

    private function ExpectCookieFailure(\Closure $Callable): void
    {
        try { $Callable(); }
        catch (\InvalidArgumentException) { return; }
        self::fail('Expected invalid cookie.');
    }
}
