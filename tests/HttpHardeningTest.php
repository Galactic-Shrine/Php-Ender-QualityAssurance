<?php

declare(strict_types=1);

use GalacticShrine\Ender\Bridge\HttpSecurity\SecurityHeadersMiddleware;
use GalacticShrine\Ender\Bridge\HttpSecurity\SecurityHeadersListener;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\HttpKernel\Event\ResponseCreatedEvent;
use GalacticShrine\Ender\HttpFoundation\ProblemJsonResponse;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\Routing\Router;
use PHPUnit\Framework\TestCase;

final class HttpHardeningTest extends TestCase
{
    public function testHeadersMiddlewareSecuresResponsesWithoutForcingHsts(): void
    {
        $Router = new Router();
        $Router->Add(['GET'], '/page', static fn (): Response => new Response('ok'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SecurityHeadersMiddleware());
        $Result = $Kernel->Handle(new Request('GET', '/page'));
        self::assertSame('nosniff', $Result->Header('x-content-type-options'));
        self::assertSame('DENY', $Result->Header('x-frame-options'));
        self::assertSame('no-referrer', $Result->Header('referrer-policy'));
        self::assertNull($Result->Header('strict-transport-security'));
    }

    public function testHstsAndCspMustBeExplicitlyEnabled(): void
    {
        $Router = new Router();
        $Router->Add(['GET'], '/page', static fn (): Response => new Response('ok'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SecurityHeadersMiddleware("default-src 'self'", true, 600));
        $Result = $Kernel->Handle(new Request('GET', '/page'));
        self::assertSame("default-src 'self'", $Result->Header('content-security-policy'));
        self::assertSame('max-age=600', $Result->Header('strict-transport-security'));
    }

    public function testEventListenerAddsHeadersToKernelGeneratedErrors(): void
    {
        $Events = new EventDispatcher();
        $Events->AddListener(ResponseCreatedEvent::class,
            new SecurityHeadersListener(new SecurityHeadersMiddleware()));
        $Kernel = new HttpKernel(new Router(), Events: $Events);
        $Result = $Kernel->Handle(new Request('GET', '/does-not-exist'));
        self::assertSame(404, $Result->StatusCode);
        self::assertSame('nosniff', $Result->Header('x-content-type-options'));
    }

    public function testHttpSessionReturnsConflictWithoutOverwritingConcurrentUpdate(): void
    {
        $Storage = new \GalacticShrine\Ender\Session\Storage\InMemorySessionStorage();
        $Manager = new \GalacticShrine\Ender\Session\SessionManager($Storage);
        $Existing = $Manager->Start();
        $Manager->Save($Existing);
        $Router = new Router();
        $Router->Add(['GET'], '/raced', static function (Request $Request) use ($Manager): Response {
            $Session = $Request->Attribute(\GalacticShrine\Ender\Session\Session::class);
            $Concurrent = $Manager->Start($Session->Id());
            $Concurrent->Set('other', true);
            $Manager->Save($Concurrent);
            $Session->Set('stale', true);
            return new Response('stale response');
        });
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new \GalacticShrine\Ender\Bridge\HttpSession\SessionMiddleware($Manager));
        $Result = $Kernel->Handle(new Request('GET', '/raced',
            ['cookie' => '__Host-ender_session=' . $Existing->Id()]));
        self::assertSame(409, $Result->StatusCode);
        self::assertSame('no-store', $Result->Header('cache-control'));
        self::assertSame(0, $Result->Cookies[0]->MaxAge);
    }

    public function testSessionConflictCarriesTranslatableMessage(): void
    {
        $Translator = new \GalacticShrine\Ender\TextManager\TextManager('en');
        $Translator->addText('fr', 'ender.session.conflict',
            'La session a changé.', 'security');
        $Error = new \GalacticShrine\Ender\Session\Exception\SessionConflictException();
        self::assertSame('La session a changé.',
            $Error->GetTranslatableMessage()->Render($Translator, 'fr'));
    }

    public function testProblemJsonResponseIsTypedAndCacheSafe(): void
    {
        $Result = new ProblemJsonResponse(403, 'Access denied');
        self::assertSame(403, $Result->StatusCode);
        self::assertSame('application/problem+json; charset=UTF-8', $Result->Header('content-type'));
        self::assertSame('no-store', $Result->Header('cache-control'));
        self::assertSame(['type' => 'about:blank', 'title' => 'Access denied', 'status' => 403],
            json_decode($Result->Content, true, flags: JSON_THROW_ON_ERROR));
    }
}
