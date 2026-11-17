<?php

declare(strict_types=1);


use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\same;
use function GalacticShrine\Ender\Tests\Support\check;
use function GalacticShrine\Ender\Tests\Support\throws;
use function GalacticShrine\Ender\Tests\Support\sampleDir;
use function GalacticShrine\Ender\Tests\Support\withTmp;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\TestPlugin;
use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\DotEnv\Exception\DotEnvException;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DependencyInjection\Exception\ContainerException;
use GalacticShrine\Ender\DependencyInjection\Exception\ServiceNotFoundException;
use GalacticShrine\Ender\Identity\IdentityManager;
use GalacticShrine\Ender\Identity\Exception\IdentityException;
use GalacticShrine\Ender\Contracts\Identity\IdentifierFactoryInterface;
use GalacticShrine\Ender\Contracts\Identity\IdentifierInterface;
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Translation\Contracts\TranslatorInterface;
use GalacticShrine\Translation\Contracts\TranslatableMessage;
use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpFoundation\JsonResponse;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\HttpKernel\HttpKernel;

final class ApplicationTest extends TestCase
{
    /** Translation contracts and TextManager translation */
    public function test01TranslationContractsAndTextManagerTranslation(): void
    {
    $Texts = new \GalacticShrine\Ender\TextManager\TextManager('en');
    check($Texts instanceof TranslatorInterface);
    $Texts->addText('fr', 'ender.config.file_not_found', 'Fichier {filename} introuvable');
    $Texts->addText('en', 'ender.config.file_not_found', 'File {filename} not found');
    same($Texts->Translate('ender.config.file_not_found', ['filename' => 'a.json'], 'fr'), 'Fichier a.json introuvable');
    same($Texts->Translate('ender.config.file_not_found', ['filename' => 'a.json'], 'es'), 'File a.json not found');
    same((new TranslatableMessage('ender.config.file_not_found', ['filename' => 'a.json'], 'Missing {filename}'))->Render($Texts, 'fr'), 'Fichier a.json introuvable');
    same((new TranslatableMessage('missing.key', ['name' => 'x'], 'No {name}'))->Render($Texts, 'fr'), 'No x');
    }

    /** All exception types can be safely localized at presentation boundary */
    public function test02AllExceptionTypesCanBeSafelyLocalizedAtPresentationBoundary(): void
    {
    $Texts = new \GalacticShrine\Ender\TextManager\TextManager('en');
    $Texts->addText('fr', 'ender.config.error', 'Erreur de configuration.', 'exceptions');
    $Texts->addText('en', 'ender.error.generic', 'An unexpected error occurred.', 'exceptions');
    $Resolver = new \GalacticShrine\Ender\ExceptionBundle\ExceptionMessageResolver();
    $Resolver->Register(\GalacticShrine\Ender\Config\Exception\ConfigException::class,
        new TranslatableMessage('ender.config.error', [], 'Configuration error.', 'exceptions'));
    same($Resolver->Resolve(new \GalacticShrine\Ender\Config\Exception\ConfigException('private details'), $Texts, 'fr'), 'Erreur de configuration.');
    same($Resolver->Resolve(new RuntimeException('secret:abc'), $Texts, 'en'), 'An unexpected error occurred.');
    same($Resolver->Resolve(new \GalacticShrine\Ender\ExceptionBundle\Exception\LocalizedException('ender.error.generic'), $Texts, 'en'), 'An unexpected error occurred.');
    }

    /** DotEnv quoted, unquoted, comments, exports and references */
    public function test03DotEnvQuotedUnquotedCommentsExportsAndReferences(): void
    {
    $Text = <<<'ENV'
# Intro
export APP_NAME="Galactic Shrine"
APP_DEBUG=true # comment
API_URL="https://example.invalid/${APP_NAME}"
LITERAL='hello $APP_NAME'
ESCAPED="the price is \$100"
EMPTY=
ENV;
    $Parsed = (new DotEnv())->Parse($Text);
    same($Parsed['APP_NAME'], 'Galactic Shrine');
    same($Parsed['APP_DEBUG'], 'true');
    same($Parsed['API_URL'], 'https://example.invalid/Galactic Shrine');
    same($Parsed['LITERAL'], 'hello $APP_NAME');
    same($Parsed['ESCAPED'], 'the price is $100');
    same($Parsed['EMPTY'], '');
    throws(DotEnvException::class, static fn () => (new DotEnv())->Parse('INVALID-LINE'));
    throws(DotEnvException::class, static fn () => (new DotEnv())->Parse('X="unterminated'));
    }

    /** DotEnv Symfony-like precedence and existing environment protection */
    public function test04DotEnvSymfonyLikePrecedenceAndExistingEnvironmentProtection(): void
    {
    withTmp(static function (string $Dir): void {
        file_put_contents($Dir . '/.env', "ENDER_TEST_ENV=base\nAPP_ENV=dev\nENDER_TEST_FOO=root\n");
        file_put_contents($Dir . '/.env.local', "ENDER_TEST_FOO=local\n");
        file_put_contents($Dir . '/.env.dev', "ENDER_TEST_FOO=development\n");
        file_put_contents($Dir . '/.env.dev.local', "ENDER_TEST_FOO=dev_local\n");
        $Previous = [];
        foreach (['APP_ENV', 'ENDER_TEST_ENV', 'ENDER_TEST_FOO'] as $Key) {
            $Previous[$Key] = [array_key_exists($Key, $_ENV), $_ENV[$Key] ?? null, array_key_exists($Key,$_SERVER), $_SERVER[$Key] ?? null];
            unset($_ENV[$Key], $_SERVER[$Key]);
        }
        try {
            $_ENV['ENDER_TEST_FOO'] = 'OS';
            $Loaded = (new DotEnv())->BootEnv($Dir);
            same($Loaded['ENDER_TEST_FOO'], 'dev_local');
            same($_ENV['ENDER_TEST_FOO'], 'OS');
            same($_ENV['ENDER_TEST_ENV'], 'base');
            same($_ENV['APP_ENV'], 'dev');
            (new DotEnv())->BootEnv($Dir, OverrideExisting: true);
            same($_ENV['ENDER_TEST_FOO'], 'dev_local');
        } finally {
            foreach ($Previous as $Key => [$HadEnv, $ValueEnv, $HadServer, $ValueServer]) {
                if ($HadEnv) { $_ENV[$Key] = $ValueEnv; } else { unset($_ENV[$Key]); }
                if ($HadServer) { $_SERVER[$Key] = $ValueServer; } else { unset($_SERVER[$Key]); }
            }
        }
    });
    }

    /** DotEnv test environment skips .env.local */
    public function test05DotEnvTestEnvironmentSkipsEnvLocal(): void
    {
    withTmp(static function (string $Dir): void {
        file_put_contents($Dir . '/.env', "ENDER_TEST_SPECIAL=base\nAPP_ENV=test\n");
        file_put_contents($Dir . '/.env.local', "ENDER_TEST_SPECIAL=local\n");
        file_put_contents($Dir . '/.env.test', "ENDER_TEST_SPECIAL=for_tests\n");
        $Previous = [$_ENV['APP_ENV'] ?? null, $_SERVER['APP_ENV'] ?? null];
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        try {
            $Parsed = (new DotEnv())->BootEnv($Dir, OverrideExisting: true);
            same($Parsed['ENDER_TEST_SPECIAL'], 'for_tests');
        } finally {
            if ($Previous[0] === null) { unset($_ENV['APP_ENV']); } else { $_ENV['APP_ENV'] = $Previous[0]; }
            if ($Previous[1] === null) { unset($_SERVER['APP_ENV']); } else { $_SERVER['APP_ENV'] = $Previous[1]; }
            unset($_ENV['ENDER_TEST_SPECIAL'], $_SERVER['ENDER_TEST_SPECIAL']);
        }
    });
    }

    /** DI container singleton, transient, alias and cycle checks */
    public function test06DIContainerSingletonTransientAliasAndCycleChecks(): void
    {
    $Container = new Container();
    $Count = 0;
    $Container->Factory('shared', static function (Container $C) use (&$Count): object {
        ++$Count; return new stdClass();
    });
    same($Container->Get('shared'), $Container->Get('shared'));
    same($Count, 1);
    $Container->Alias('other', 'shared');
    same($Container->Get('other'), $Container->Get('shared'));
    $Container->Factory('transient', static fn (Container $C): object => new stdClass(), false);
    check($Container->Get('transient') !== $Container->Get('transient'));
    throws(ServiceNotFoundException::class, static fn () => $Container->Get('missing'));
    $Container->Factory('a', static fn (Container $C): mixed => $C->Get('b'));
    $Container->Factory('b', static fn (Container $C): mixed => $C->Get('a'));
    throws(ContainerException::class, static fn () => $Container->Get('a'));
    $Container->Alias('foo', 'bar'); $Container->Alias('bar', 'foo');
    throws(ContainerException::class, static fn () => $Container->Get('foo'));
    }

    /** Identity manager switches providers without changing business APIs */
    public function test07IdentityManagerSwitchesProvidersWithoutChangingBusinessAPIs(): void
    {
    $Manager = new IdentityManager();
    throws(IdentityException::class, static fn () => $Manager->Generate());
    $Factory = new class implements IdentifierFactoryInterface {
        public function Generate(): IdentifierInterface { return $this->FromString('id-1'); }
        public function FromString(string $Value): IdentifierInterface {
            return new readonly class($Value) implements IdentifierInterface {
                public function __construct(private string $Value) {}
                public function GetType(): string { return 'custom'; }
                public function ToStorageString(): string { return $this->Value; }
                public function __toString(): string { return $this->Value; }
            };
        }
    };
    $Manager->Register('custom', $Factory);
    $Manager->Select('custom');
    same($Manager->Generate()->ToStorageString(), 'id-1');
    same($Manager->FromString('id-20')->GetType(), 'custom');
    throws(IdentityException::class, static fn () => $Manager->Select('missing'));
    }

    /** Framework bundle provides GsId by default without Symfony/Twig */
    public function test08FrameworkBundleProvidesGsIdByDefaultWithoutSymfonyTwig(): void
    {
    $Runtime = \GalacticShrine\Ender\FrameworkBundle\FrameworkFactory::Create(sys_get_temp_dir(), false);
    $Identity = $Runtime->Services()->Get(IdentityManager::class);
    same($Identity->GetProvider(), 'gsid');
    same($Runtime->Services()->Get(\GalacticShrine\Ender\Config\ConfigRepository::class)->all(), []);
    check($Runtime->Services()->Get(\GalacticShrine\Ender\TextManager\TextManager::class) instanceof TranslatorInterface);
    }

    /** GsId bridge integration when Composer dependency is installed */
    public function test09GsIdBridgeIntegrationWhenComposerDependencyIsInstalled(): void
    {
    if (!class_exists(\GalacticShrine\GsId\GsId::class)) {
        $this->markTestSkipped('galactic-shrine/gsid not installed; run composer install to test integration');
    }
    $Factory = new \GalacticShrine\Ender\Bridge\GsId\GsIdFactory();
    $Id = $Factory->Generate();
    same($Id->GetType(), 'gsid');
    same(strlen($Id->ToStorageString()), 64);
    same($Factory->FromString((string) $Id)->ToStorageString(), $Id->ToStorageString());
    }

    /** Runtime boot without HTTP server */
    public function test10RuntimeBootWithoutHTTPServer(): void
    {
    withTmp(static function (string $Dir): void {
        file_put_contents($Dir . '/.env', "ENDER_RUNTIME_X=okay\n");
        $Runtime = new Runtime($Dir);
        check(!$Runtime->IsBooted());
        $Vars = $Runtime->Boot();
        same($Vars['ENDER_RUNTIME_X'], 'okay');
        check($Runtime->IsBooted());
        same($Runtime->Services()->Get(Runtime::class), $Runtime);
        unset($_ENV['ENDER_RUNTIME_X'], $_SERVER['ENDER_RUNTIME_X']);
    });
    }

    /** Console application and console output */
    public function test11ConsoleApplicationAndConsoleOutput(): void
    {
    $Application = new Application();
    $Application->Add(new class implements CommandInterface {
        public function GetName(): string { return 'greet:user'; }
        public function GetDescription(): string { return 'Example greeting'; }
        public function Execute(array $Arguments, OutputInterface $Output): int {
            $Output->Writeln('Hello ' . ($Arguments[0] ?? 'world'));
            return 0;
        }
    });
    $Output = new BufferedOutput();
    same($Application->Run(['greet:user','James'], $Output), 0);
    same($Output->GetStdout(), "Hello James\n");
    same($Application->Run(['unknown'], $Output), 1);
    check(str_contains($Output->GetStderr(), 'Unknown command'));
    }

    /** HTTP routing, JSON response, parameter matching and 405/404 */
    public function test12HTTPRoutingJSONResponseParameterMatchingAnd405404(): void
    {
    $Router = new Router();
    $Router->Add(['GET'], '/users/{id}', static fn (Request $Request, array $Params): Response => new JsonResponse(['id' => $Params['id']]));
    $Kernel = new HttpKernel($Router);
    $Response = $Kernel->Handle(new Request('GET','/users/Hello%20World'));
    same($Response->StatusCode, 200);
    same(json_decode($Response->Content, true), ['id' => 'Hello World']);
    same($Kernel->Handle(new Request('POST', '/users/42'))->StatusCode, 405);
    same($Kernel->Handle(new Request('GET', '/unknown'))->StatusCode, 404);
    $Router->Add(['GET'], '/broken', static fn (): string => 'bad');
    same($Kernel->Handle(new Request('GET', '/broken'))->StatusCode, 500);
    throws(InvalidArgumentException::class, static fn () => new Response('ok', 200, ['test' => "bad\r\nInjected:1"]));
    }

}
