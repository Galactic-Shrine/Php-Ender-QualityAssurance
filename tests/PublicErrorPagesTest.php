<?php

declare(strict_types=1);

use GalacticShrine\Ender\Application\{ApiKernel, Configuration, Kernel, ModuleInterface, WebKernel};
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DevTool\DevToolModule;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\HttpFoundation\{Cookie, HttpException, Request, Response};
use GalacticShrine\Ender\HttpKernel\Event\KernelExceptionEvent;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\WebAppBundle\{WebAppFactory, WebApplication};
use GalacticShrine\Odyssey\Environment\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class PublicErrorRoutesFixture implements ModuleInterface
{
    public function Register(Container $Services, Configuration $Configuration): void
    {
        $Router = $Services->Get(Router::class);
        $Router->Add(['GET'], '/forbidden', static fn () => throw new HttpException(403,
            'private permission details', new RuntimeException('private cause')));
        $Router->Add(['GET'], '/temporarily-unavailable', static fn () => throw new HttpException(503,
            'internal credentials at D:/private/config.php', Headers: [
                'Retry-After' => '60', 'Vary' => 'Origin', 'Content-Length' => '9', 'ETag' => '"original"',
                'Content-Security-Policy' => "default-src 'none'",
            ]));
        $Router->Add(['GET'], '/challenge', static fn () => throw new HttpException(401, Headers: [
            'WWW-Authenticate' => 'Bearer realm="example"',
        ]));
        $Router->Add(['GET'], '/failure', static fn () => throw new RuntimeException('dsn=private database'));
        $Router->Add(['GET'], '/json', static fn () => new Response('{"error":"missing"}', 404, [
            'content-type' => 'application/problem+json', 'vary' => 'Origin',
        ]));
        $Router->Add(['GET'], '/text', static fn () => new Response('Plain application response', 403));
        $Router->Add(['GET'], '/listener', static fn () => throw new HttpException(404));
        $Services->Get(EventDispatcher::class)->AddListener(KernelExceptionEvent::class,
            static function (KernelExceptionEvent $Event): void {
                if ($Event->Request->Path === '/listener') {
                    $Event->Response = (new Response('<p>Application listener</p>', 404, ['content-type' => 'text/html']))
                        ->WithCookie(new Cookie('test-cookie', 'fixture'));
                }
            });
    }
}

final class PublicErrorPagesTest extends TestCase
{
    public function testProductionRendersApplicationViewsUsingTheActiveCatalogue(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            file_put_contents($Root . '/Templates/Errors/403.odyssey',
                '<main data-view="forbidden" lang="{{ locale }}">{{ status }} {{ message }}</main>');
            file_put_contents($Root . '/Templates/Errors/404.odyssey',
                '<main data-view="missing">{{ status }} {{ "ender.http.not_found" | trans("http") }}</main>');

            $Kernel = new WebKernel($Root);
            $Forbidden = $Kernel->Handle($this->Browser('/forbidden'));
            self::assertSame(403, $Forbidden->StatusCode);
            self::assertSame('text/html; charset=UTF-8', $Forbidden->Header('content-type'));
            self::assertSame('<main data-view="forbidden" lang="fr">403 Accès refusé</main>', $Forbidden->Content);
            self::assertSame('private, no-store', $Forbidden->Header('cache-control'));
            self::assertSame('nosniff', $Forbidden->Header('x-content-type-options'));
            self::assertSame('Accept', $Forbidden->Header('vary'));

            $Missing = $Kernel->Handle($this->Browser('/missing'));
            self::assertSame(404, $Missing->StatusCode);
            self::assertSame('<main data-view="missing">404 Page introuvable</main>', $Missing->Content);
            $Head = $Kernel->Handle($this->Browser('/forbidden', 'HEAD'));
            self::assertSame(403, $Head->StatusCode);
            self::assertSame($Forbidden->Header('content-type'), $Head->Header('content-type'));
            self::assertSame('', $Head->Content);
        }, Templates: 'Templates/Errors');
    }

    public function testDedicatedPagesWorkWithoutAProjectTemplatesDirectory(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            $Kernel = new WebKernel($Root);
            $Forbidden = $Kernel->Handle($this->Browser('/forbidden'));
            self::assertSame(403, $Forbidden->StatusCode);
            self::assertStringContainsString('data-ender-error="403"', $Forbidden->Content);
            self::assertStringContainsString('<h1>403 · Accès refusé</h1>', $Forbidden->Content);
            self::assertStringNotContainsString('private permission details', $Forbidden->Content);
            self::assertSame('text/html; charset=UTF-8', $Forbidden->Header('content-type'));

            $Missing = $Kernel->Handle($this->Browser('/missing'));
            self::assertSame(404, $Missing->StatusCode);
            self::assertStringContainsString('data-ender-error="404"', $Missing->Content);
            self::assertStringContainsString('<h1>404 · Page introuvable</h1>', $Missing->Content);
        }, Templates: null);
    }

    public function testAnotherStatusIsCustomizableInTheConfiguredTemplatesRoot(): void
    {
        withTmp(function (string $Root): void {
            $Directory = $Root . '/VuesDuSite';
            mkdir($Directory . '/Errors', 0700, true);
            file_put_contents($Directory . '/Errors/429.odyssey', '<main data-view="custom">{{ status }} · {{ message }}</main>');
            file_put_contents($Directory . '/Errors/404.ODYSSEY', '<p>Incorrect filename case</p>');
            $Web = WebAppFactory::Create($Root, $Directory, LoadDotEnv: false);
            try {
                $Web->EnablePublicErrorPages();
                $Web->Router()->Add(['GET'], '/limited', static fn () => throw new HttpException(429, Headers: ['Retry-After' => '15']));
                $Limited = $Web->Handle($this->Browser('/limited'));
                self::assertSame(429, $Limited->StatusCode);
                self::assertSame('<main data-view="custom">429 · Request Failed</main>', $Limited->Content);
                self::assertSame('15', $Limited->Header('retry-after'));
                self::assertStringContainsString('data-ender-error="404"', $Web->Handle($this->Browser('/missing'))->Content);
            } finally {
                $Web->Terminate();
            }
        });
    }

    public function testIncorrectDirectoryCaseIsIgnoredEvenOnWindows(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            file_put_contents($Root . '/templates/errors/404.odyssey', '<p>Incorrect directory case</p>');
            $Missing = (new WebKernel($Root))->Handle($this->Browser('/missing'));
            self::assertStringContainsString('data-ender-error="404"', $Missing->Content);
            self::assertStringNotContainsString('Incorrect directory case', $Missing->Content);
        }, Templates: 'templates/errors');
    }

    public function testWebKernelRendersAllRegisteredStatusesAndPreservesTheGenericCodes(): void
    {
        $Registered = [400, 401, ...range(403, 417), ...range(421, 426), 428, 429, 431, 451, ...range(500, 508), 511];
        $Directory = dirname(__DIR__, 2) . '/Php-Ender-WebAppBundle/Templates/Errors';
        $Views = array_map(static fn (string $Name): string => basename($Name, '.odyssey'), glob($Directory . '/*.odyssey'));
        self::assertEqualsCanonicalizing([...array_map('strval', $Registered), 'Default', 'Layout'], $Views);

        withTmp(function (string $Root) use ($Registered): void {
            $Web = WebAppFactory::Create($Root, $Root . '/Templates', LoadDotEnv: false);
            try {
                $Web->EnablePublicErrorPages();
                $Web->Router()->Add(['GET'], '/status/{code}', static fn (Request $Request, array $Parameters) => throw new HttpException(
                    (int) $Parameters['code'], 'private exception message', Headers: ['X-Test-Header' => 'preserved'],
                ));
                foreach (range(400, 599) as $Status) {
                    $Response = $Web->Handle($this->Browser('/status/' . $Status));
                    $Type = in_array($Status, $Registered, true) ? (string) $Status : 'default';
                    self::assertSame($Status, $Response->StatusCode);
                    self::assertSame('preserved', $Response->Header('x-test-header'));
                    self::assertStringContainsString('data-ender-error="' . $Type . '"', $Response->Content, (string) $Status);
                    self::assertStringContainsString('<h1>' . $Status . ' · ', $Response->Content);
                    self::assertStringNotContainsString('private exception message', $Response->Content);
                }
            } finally {
                $Web->Terminate();
            }
        });
    }

    public function testMissingOrBrokenProjectViewsUseDedicatedPagesWithoutLosingProtocolHeaders(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            file_put_contents($Root . '/templates/Errors/503.odyssey',
                '{% include "Errors/PrivateTemplatePath.odyssey" %}');
            $Kernel = new WebKernel($Root);
            $Unavailable = $Kernel->Handle($this->Browser('/temporarily-unavailable'));
            self::assertSame(503, $Unavailable->StatusCode);
            self::assertSame('text/html; charset=UTF-8', $Unavailable->Header('content-type'));
            self::assertStringContainsString('data-ender-error="503"', $Unavailable->Content);
            self::assertStringContainsString('<h1>503 · Internal Server Error</h1>', $Unavailable->Content);
            foreach (['credentials', 'D:/private', 'PrivateTemplatePath', 'Call stack', 'HttpException'] as $Private) {
                self::assertStringNotContainsString($Private, $Unavailable->Content);
            }
            self::assertSame('60', $Unavailable->Header('retry-after'));
            self::assertSame("default-src 'none'", $Unavailable->Header('content-security-policy'));
            self::assertSame('Origin, Accept', $Unavailable->Header('vary'));
            self::assertNull($Unavailable->Header('content-length'));
            self::assertNull($Unavailable->Header('etag'));
            self::assertNull($Unavailable->Header('x-ender-development-error'));

            $Failure = $Kernel->Handle($this->Browser('/failure'));
            self::assertSame(500, $Failure->StatusCode);
            self::assertStringContainsString('data-ender-error="500"', $Failure->Content);
            self::assertStringContainsString('<h1>500 · Internal Server Error</h1>', $Failure->Content);
            self::assertStringNotContainsString('private database', $Failure->Content);

            $Missing = $Kernel->Handle($this->Browser('/missing'));
            self::assertSame(404, $Missing->StatusCode);
            self::assertStringContainsString('data-ender-error="404"', $Missing->Content);
            self::assertStringContainsString('<h1>404 · &lt;Missing&gt;</h1>', $Missing->Content);
            self::assertSame('Bearer realm="example"', $Kernel->Handle($this->Browser('/challenge'))->Header('www-authenticate'));
            $WrongMethod = $Kernel->Handle($this->Browser('/forbidden', 'POST'));
            self::assertSame(405, $WrongMethod->StatusCode);
            self::assertStringContainsString('GET', $WrongMethod->Header('allow', ''));
            self::assertStringContainsString('data-ender-error="405"', $WrongMethod->Content);
            self::assertStringContainsString('<h1>405 · Method Not Allowed</h1>', $WrongMethod->Content);
        }, Locale: 'en');
    }

    public function testNegotiationAndApplicationOwnedResponsesPreserveExistingFormats(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            $Kernel = new WebKernel($Root);
            try {
                $Web = $Kernel->Services()->Get(WebApplication::class);
                foreach (['', '*/*', 'application/json', 'application/problem+json, text/html;q=0.2',
                    'text/html;q=0, */*;q=1', 'text/html;q=0.2, text/*;q=0.9', 'text/html; charset=iso-8859-1'] as $Accept) {
                    $Missing = $Web->Handle(new Request('GET', '/missing', ['accept' => $Accept]));
                    self::assertSame(404, $Missing->StatusCode, $Accept);
                    self::assertSame('text/plain; charset=UTF-8', $Missing->Header('content-type'), $Accept);
                    self::assertSame('Page introuvable', $Missing->Content, $Accept);
                    self::assertSame('Accept', $Missing->Header('vary'));
                }
                $Html = $Web->Handle(new Request('GET', '/missing', [
                    'Accept' => 'application/json;profile="urn:one,two";q=0.4, TEXT/HTML; charset="UTF-8";q=0.8, */*;q=0.1',
                ]));
                self::assertSame('text/html; charset=UTF-8', $Html->Header('content-type'));

                $Json = $Web->Handle($this->Browser('/json'));
                self::assertSame(404, $Json->StatusCode);
                self::assertSame('application/problem+json', $Json->Header('content-type'));
                self::assertSame('{"error":"missing"}', $Json->Content);
                self::assertSame('Origin', $Json->Header('vary'));
                self::assertSame('Plain application response', $Web->Handle($this->Browser('/text'))->Content);
                $Custom = $Web->Handle($this->Browser('/listener'));
                self::assertSame('<p>Application listener</p>', $Custom->Content);
                self::assertSame('test-cookie', $Custom->Cookies[0]->Name);
            } finally {
                $Kernel->Terminate();
            }

            $Api = (new ApiKernel($Root))->Handle($this->Browser('/missing'));
            self::assertSame(404, $Api->StatusCode);
            self::assertSame('text/plain; charset=UTF-8', $Api->Header('content-type'));
            self::assertSame('Page introuvable', $Api->Content);
            self::assertNull($Api->Header('vary'));
        });
    }

    public function testRenderingWarningsAndPartialOutputStayOutOfPublicResponses(): void
    {
        $this->WithApplication('prod', function (string $Root): void {
            file_put_contents($Root . '/templates/Errors/404.odyssey', '{{ message | broken_filter }}');
            $Kernel = new WebKernel($Root);
            $Kernel->Services()->Get(Environment::class)->RegisterFilter('broken_filter', static function (): never {
                echo 'partial diagnostic output';
                trigger_error('private warning details', E_USER_WARNING);
                throw new LogicException('Expected the warning to abort rendering.');
            });
            ob_start();
            try {
                $Missing = $Kernel->Handle($this->Browser('/missing'));
                self::assertSame('', ob_get_contents());
            } finally {
                ob_end_clean();
            }
            self::assertSame(404, $Missing->StatusCode);
            self::assertStringContainsString('data-ender-error="404"', $Missing->Content);
            self::assertStringContainsString('<h1>404 · Page introuvable</h1>', $Missing->Content);
            self::assertStringNotContainsString('private warning details', $Missing->Content);
        });
    }

    public function testDevelopmentStillUsesDevToolForLocalDiagnostics(): void
    {
        $this->WithApplication('dev', function (string $Root): void {
            file_put_contents($Root . '/templates/Errors/503.odyssey', '<p>Production view</p>');
            $Kernel = new WebKernel($Root);
            $Response = $Kernel->Handle($this->Browser('/temporarily-unavailable'));
            self::assertSame(503, $Response->StatusCode);
            self::assertSame('1', $Response->Header('x-ender-development-error'));
            self::assertNotNull($Response->Header('x-devtool-token'));
            self::assertStringContainsString('Pile d’appels', $Response->Content);
            self::assertStringNotContainsString('Production view', $Response->Content);
            self::assertStringNotContainsString('internal credentials', $Response->Content);
            self::assertSame('60', $Response->Header('retry-after'));
            self::assertSame('Page introuvable', $Kernel->Handle($this->Browser('/missing'))->Content);
        });
    }

    public static function InactivePages(): array
    {
        return ['explicit opt-out' => ['prod', false], 'test environment' => ['test', true]];
    }

    #[DataProvider('InactivePages')]
    public function testPagesCanBeDisabledAndAreInactiveInTest(string $Environment, bool $Enabled): void
    {
        $this->WithApplication($Environment, function (string $Root): void {
            file_put_contents($Root . '/templates/Errors/404.odyssey', '<p>Production view</p>');
            $Missing = (new WebKernel($Root))->Handle($this->Browser('/missing'));
            self::assertSame(404, $Missing->StatusCode);
            self::assertSame('text/plain; charset=UTF-8', $Missing->Header('content-type'));
            self::assertSame('Page introuvable', $Missing->Content);
        }, Enabled: $Enabled);
    }

    private function Browser(string $Path, string $Method = 'GET'): Request
    {
        return new Request($Method, $Path, [
            'accept' => 'text/html, application/xhtml+xml, application/xml;q=0.9, */*;q=0.8',
            'host' => 'localhost',
        ], Attributes: ['client_ip' => '127.0.0.1']);
    }

    private function WithApplication(string $Environment, Closure $Test, string $Locale = 'fr', ?bool $Enabled = null,
        ?string $Templates = 'templates/Errors'): void
    {
        withTmp(function (string $Root) use ($Environment, $Test, $Locale, $Enabled, $Templates): void {
            $Saved = [$_SERVER, $_ENV];
            try {
                $_SERVER['APP_ENV'] = $Environment;
                $_SERVER['APP_DEBUG'] = '1';
                $_SERVER['ENDER_CONFIG_BACKEND'] = 'json';
                $_SERVER['ENDER_CONFIG_PATH'] = $Root . '/config';
                $_SERVER['ENDER_CONFIG_KEY'] = 'public-errors';
                $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = '';
                $_SERVER['ENDER_CONFIG_LAYOUT'] = 'documents';
                if ($Templates !== null) {
                    mkdir($Root . '/' . $Templates, 0700, true);
                }
                mkdir($Root . '/translations');
                file_put_contents($Root . '/translations/http.en.json', '{"ender.http.not_found":"<Missing>"}');
                $Parameters = ['framework' => ['locale' => $Locale], 'devtool' => ['enabled' => true]];
                if ($Enabled !== null) {
                    $Parameters['odyssey'] = ['public_error_pages' => $Enabled];
                }
                file_put_contents($Root . '/seed.json', json_encode([
                    'schema' => 1,
                    'parameters' => $Parameters,
                    'modules' => [PublicErrorRoutesFixture::class => ['all' => true], DevToolModule::class => ['dev' => true]],
                    'services' => [], 'commands' => [], 'routes' => [], 'environments' => [],
                ], JSON_THROW_ON_ERROR));
                $Output = new BufferedOutput();
                self::assertSame(0, (new Kernel($Root))->Console(
                    ['config:init', '--file=' . $Root . '/seed.json', '--execute'], $Output), $Output->GetStderr());
                $Test($Root);
            } finally {
                [$_SERVER, $_ENV] = $Saved;
            }
        });
    }
}
