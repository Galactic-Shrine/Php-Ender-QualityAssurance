<?php

declare(strict_types=1);

use GalacticShrine\Ender\Authentication\Session\SessionAuthenticator;
use GalacticShrine\Ender\Authentication\Token\BearerTokenAuthenticator;
use GalacticShrine\Ender\Authentication\Token\InMemoryTokenProvider;
use GalacticShrine\Ender\Authentication\User\InMemoryUserProvider;
use GalacticShrine\Ender\Authentication\User\UserAccount;
use GalacticShrine\Ender\Bridge\HttpSecurity\AuthenticationMiddleware;
use GalacticShrine\Ender\Bridge\HttpSecurity\AuthorizationMiddleware;
use GalacticShrine\Ender\Bridge\HttpSecurity\CsrfMiddleware;
use GalacticShrine\Ender\Bridge\HttpSession\SessionMiddleware;
use GalacticShrine\Ender\Csrf\CsrfTokenManager;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Security\Authorization\AuthorizationChecker;
use GalacticShrine\Ender\Security\Authorization\RolePermissionProvider;
use GalacticShrine\Ender\Security\Principal;
use GalacticShrine\Ender\Session\Session;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use GalacticShrine\Ender\TextManager\TextManager;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;

final class HttpSecurityTest extends TestCase
{
    public function testAuthenticationMiddlewareRejectsMissingInvalidAndMalformedBearer(): void
    {
        $Router = new Router();
        $Router->Add(['GET'], '/protected', static function (Request $Request): Response {
            return new Response($Request->Attribute(Principal::class)?->Id->ToStorageString() ?? 'missing');
        });
        $Tokens = new InMemoryTokenProvider();
        $Principal = (new UserAccount(TestIds()->Generate(), 'alice', 'hash'))->ToPrincipal();
        $Token = bin2hex(random_bytes(32));
        $Tokens->Add($Token, $Principal);
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new AuthenticationMiddleware(new BearerTokenAuthenticator($Tokens)));
        self::assertSame(401, $Kernel->Handle(new Request('GET', '/protected'))->StatusCode);
        self::assertSame(401, $Kernel->Handle(new Request('GET', '/protected', ['authorization' => 'Basic abc']))->StatusCode);
        self::assertSame(401, $Kernel->Handle(new Request('GET', '/protected', ['authorization' => 'Bearer invalid']))->StatusCode);
        $Result = $Kernel->Handle(new Request('GET', '/protected', ['authorization' => 'Bearer ' . $Token]));
        self::assertSame(200, $Result->StatusCode);
        self::assertSame($Principal->Id->ToStorageString(), $Result->Content);
    }

    public function testAuthorizationMiddlewareReactsToLivePermissionChanges(): void
    {
        $Roles = new RolePermissionProvider();
        $Principal = (new UserAccount(TestIds()->Generate(), 'alice', 'hash', ['ROLE_EDITOR']))->ToPrincipal();
        $Token = bin2hex(random_bytes(32));
        $Tokens = new InMemoryTokenProvider();
        $Tokens->Add($Token, $Principal);
        $Router = new Router();
        $Router->Add(['GET'], '/admin', static fn (): Response => new Response('secret'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new AuthenticationMiddleware(new BearerTokenAuthenticator($Tokens)));
        $Kernel->AddMiddleware(new AuthorizationMiddleware(new AuthorizationChecker($Roles),
            static fn (Request $Request): ?string => $Request->Path === '/admin' ? 'admin.read' : null));
        $Request = new Request('GET', '/admin', ['authorization' => 'Bearer ' . $Token]);
        self::assertSame(403, $Kernel->Handle($Request)->StatusCode);
        $Roles->SetRole('ROLE_EDITOR', ['admin.read']);
        self::assertSame('secret', $Kernel->Handle($Request)->Content);
        $Roles->SetRole('ROLE_EDITOR', []);
        self::assertSame(403, $Kernel->Handle($Request)->StatusCode);
    }

    public function testBrowserSessionLoginAndAuthRequireNoSymfonyOrTwig(): void
    {
        $Id = TestIds()->Generate();
        $Users = new InMemoryUserProvider();
        $Users->Set(new UserAccount($Id, 'alice', 'hash', ['ROLE_MEMBER']));
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Auth = new SessionAuthenticator($Users, $Sessions);
        $Router = new Router();
        $Router->Add(['GET'], '/login', static function (Request $Request) use ($Auth, $Users): Response {
            $Auth->Login($Request->Attribute(Session::class), $Users->FindByUsername('alice')->ToPrincipal());
            return new Response('signed in');
        });
        $Router->Add(['GET'], '/account', static function (Request $Request): Response {
            return new Response($Request->Attribute(Principal::class)?->Roles()[0] ?? 'missing');
        });
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $Kernel->AddMiddleware(new AuthenticationMiddleware(SessionAuth: $Auth, Required: false));
        $Login = $Kernel->Handle(new Request('GET', '/login'));
        $Cookie = $Login->Cookies[0]->Value;
        self::assertSame('ROLE_MEMBER', $Kernel->Handle(new Request('GET', '/account',
            ['cookie' => '__Host-ender_session=' . $Cookie]))->Content);
        $Users->Set(new UserAccount($Id, 'alice', 'hash', ['ROLE_ADMIN']));
        self::assertSame('ROLE_ADMIN', $Kernel->Handle(new Request('GET', '/account',
            ['cookie' => '__Host-ender_session=' . $Cookie]))->Content);
    }

    public function testCsrfMiddlewareProtectsStateChangesAndRejectsReplay(): void
    {
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Tokens = new CsrfTokenManager();
        $Router = new Router();
        $Router->Add(['GET'], '/profile', static function (Request $Request) use ($Tokens): Response {
            return new Response($Tokens->Generate($Request->Attribute(Session::class), 'POST:/profile'));
        });
        $Router->Add(['POST'], '/profile', static fn (): Response => new Response('updated'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $Kernel->AddMiddleware(new CsrfMiddleware($Tokens));
        $Page = $Kernel->Handle(new Request('GET', '/profile'));
        $Cookie = '__Host-ender_session=' . $Page->Cookies[0]->Value;
        $Denied = $Kernel->Handle(new Request('POST', '/profile', ['cookie' => $Cookie]));
        self::assertSame(403, $Denied->StatusCode);
        $Request = new Request('POST', '/profile', ['cookie' => $Cookie, 'x-csrf-token' => $Page->Content]);
        self::assertSame('updated', $Kernel->Handle($Request)->Content);
        self::assertSame(403, $Kernel->Handle($Request)->StatusCode);
    }

    public function testAuthenticationErrorTextCanBeTranslatedWithoutTextManagerDependency(): void
    {
        $Translations = new TextManager('en');
        $Translations->addText('fr', 'ender.security.unauthorized', 'Authentification requise.', 'security');
        $Router = new Router();
        $Router->Add(['GET'], '/private', static fn (): Response => new Response('secret'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new AuthenticationMiddleware(Translator: $Translations, Locale: 'fr'));
        self::assertSame('Authentification requise.', $Kernel->Handle(new Request('GET', '/private'))->Content);
    }

    public function testCsrfMiddlewareAcceptsNormalHtmlUrlEncodedFormSubmission(): void
    {
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Tokens = new CsrfTokenManager();
        $Router = new Router();
        $Router->Add(['GET'], '/form', static fn (Request $Request): Response => new Response(
            $Tokens->Generate($Request->Attribute(Session::class), 'POST:/form')));
        $Router->Add(['POST'], '/form', static fn (): Response => new Response('saved'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $Kernel->AddMiddleware(new CsrfMiddleware($Tokens));
        $Page = $Kernel->Handle(new Request('GET', '/form'));
        $Cookies = '__Host-ender_session=' . $Page->Cookies[0]->Value;
        $Request = new Request('POST', '/form', ['cookie' => $Cookies,
            'content-type' => 'application/x-www-form-urlencoded'], '_csrf_token=' . urlencode($Page->Content));
        self::assertSame(200, $Kernel->Handle($Request)->StatusCode);
        self::assertSame(403, $Kernel->Handle($Request)->StatusCode);
    }

    public function testCsrfConsumptionPersistsIfApplicationThrows(): void
    {
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Tokens = new CsrfTokenManager();
        $Router = new Router();
        $Router->Add(['GET'], '/form', static fn (Request $Request): Response => new Response(
            $Tokens->Generate($Request->Attribute(Session::class), 'POST:/form')));
        $Router->Add(['POST'], '/form', static function (): Response {
            throw new \RuntimeException('Backend failure after CSRF validation');
        });
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $Kernel->AddMiddleware(new CsrfMiddleware($Tokens));
        $Page = $Kernel->Handle(new Request('GET', '/form'));
        $Request = new Request('POST', '/form', ['cookie' => '__Host-ender_session=' . $Page->Cookies[0]->Value,
            'x-csrf-token' => $Page->Content]);
        self::assertSame(500, $Kernel->Handle($Request)->StatusCode);
        self::assertSame(403, $Kernel->Handle($Request)->StatusCode);
    }

    public function testInvalidExplicitBearerDoesNotFallBackToValidBrowserSession(): void
    {
        $Users = new InMemoryUserProvider();
        $Account = new UserAccount(TestIds()->Generate(), 'alice', 'hash');
        $Users->Set($Account);
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Session = $Sessions->Start();
        $Auth = new SessionAuthenticator($Users, $Sessions);
        $Auth->Login($Session, $Account->ToPrincipal());
        $Sessions->Save($Session);
        $Router = new Router();
        $Router->Add(['GET'], '/private', static fn (): Response => new Response('private'));
        $Kernel = new HttpKernel($Router);
        $Kernel->AddMiddleware(new SessionMiddleware($Sessions));
        $Kernel->AddMiddleware(new AuthenticationMiddleware(new BearerTokenAuthenticator(new InMemoryTokenProvider()), $Auth));
        $Result = $Kernel->Handle(new Request('GET', '/private', ['cookie' => '__Host-ender_session=' . $Session->Id(),
            'authorization' => 'Bearer wrong']));
        self::assertSame(401, $Result->StatusCode);
    }
}
