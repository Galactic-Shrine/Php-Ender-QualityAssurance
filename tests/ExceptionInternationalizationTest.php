<?php

declare(strict_types=1);

use GalacticShrine\Ender\Config\Exception\ConfigException;
use GalacticShrine\Ender\Console\Application as Console;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\DotEnv\Exception\DotEnvException;
use GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog;
use GalacticShrine\Ender\ExceptionBundle\ExceptionMessageResolver;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Session\Flash\FlashBag;
use GalacticShrine\Ender\Session\Session;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Translation\Contracts\TranslatableExceptionInterface;
use GalacticShrine\Translation\Contracts\TranslatorInterface;
use GalacticShrine\Translation\Contracts\ExceptionMessages;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class ExceptionInternationalizationTest extends TestCase
{
    public function testOfficialRepresentationsAreIdenticalAndCoverExplicitDescriptors(): void
    {
        $canonical = new TextManager();
        ExceptionCatalog::populate($canonical, 'json');
        $messages = $canonical->all()['exceptions'];
        self::assertArrayHasKey('en', $messages);
        self::assertArrayHasKey('fr', $messages);
        self::assertSame(array_keys($messages['en']), array_keys($messages['fr']));
        foreach (['xml', 'yaml', 'xlf'] as $format) {
            $catalogue = new TextManager();
            ExceptionCatalog::populate($catalogue, $format);
            self::assertSame($messages, $catalogue->all()['exceptions'], $format);
        }
        $Native = [];
        $Covered = 0;
        $Generic = [];
        foreach (EnderPackageManifests() as $manifest) {
            $Package = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR)['name'];
            $paths = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator(dirname($manifest), FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $path): bool => !$path->isDir() || !in_array($path->getFilename(),
                    ['.git', 'vendor', 'var', 'tests', 'tools', '.phpunit.cache', 'examples', 'integration'], true),
            );
            foreach (new RecursiveIteratorIterator($paths) as $path) {
                if ($path->getExtension() !== 'php') { continue; }
                $Source = file_get_contents($path->getPathname());
                if (preg_match('/^namespace (GalacticShrine\\\\Ender\\\\[\\w\\\\]+)\s*;/m', $Source, $Namespace)
                    && preg_match('/^\s*(?:(?:final|abstract)\s+)?class\s+(\w+Exception)\s+extends\s+/m', $Source, $Type)) {
                    $Class = $Namespace[1] . '\\' . $Type[1];
                    self::assertTrue(is_subclass_of($Class, TranslatableExceptionInterface::class), $Class);
                    $Native[] = $Class;
                }
                preg_match_all("/::ForPublicMessage\('([^']+)'/", $Source, $keys);
                foreach ($keys[1] as $key) {
                    self::assertArrayHasKey($key, $messages['en']);
                    self::assertArrayHasKey($key, $messages['fr']);
                }
                if ($Package === 'ender/asset') {
                    preg_match_all("/new AssetException\(\s*'([^']+)'/", $Source, $assetKeys);
                    foreach ($assetKeys[1] as $key) {
                        self::assertArrayHasKey($key, $messages['en']);
                        self::assertArrayHasKey($key, $messages['fr']);
                        ++$Covered;
                    }
                }
                if (str_starts_with($Package, 'ender/') &&
                    !in_array($Package, ['ender/recipes', 'ender/composer-extension', 'ender/odyssey-admin-bridge'], true)) {
                    $Covered += $this->CheckNativeMessages($path, $Source, $messages, $Generic);
                }
            }
        }
        self::assertNotEmpty($Native);
        self::assertGreaterThanOrEqual(324, $Covered);
        self::assertSame(['DevelopmentErrors.php:ErrorException'], $Generic);
        foreach ($messages['en'] as $key => $english) {
            preg_match_all('/\{([a-z]+)\}/', $english, $left);
            preg_match_all('/\{([a-z]+)\}/', $messages['fr'][$key], $right);
            self::assertEqualsCanonicalizing($left[1], $right[1], $key);
        }
    }

    public function testAuditFindsThePublicKeyAfterAMultilineExceptionConstructor(): void
    {
        $Source = <<<'PHP'
            <?php
            throw ExceptionMessages::Attach(
                new \UnexpectedValueException("Invalid application module '$Class': "
                    . sprintf('%s (%s)', 'ender.config.diagnostic_only', $Class)),
                'ender.config.module_incompatible',
            );
            PHP;
        $Messages = [
            'en' => ['ender.config.module_incompatible' => 'A configured application module is incompatible.'],
            'fr' => ['ender.config.module_incompatible' => 'Un module configuré est incompatible.'],
        ];
        $Generic = [];

        self::assertSame(1, $this->CheckNativeMessages(new SplFileInfo('module-fixture.php'), $Source, $Messages, $Generic));
        self::assertSame([], $Generic);
    }

    public function testAuditRejectsAnUncataloguedKeyAfterAMultilineExceptionConstructor(): void
    {
        $Source = <<<'PHP'
            <?php
            throw ExceptionMessages::Attach(
                new \UnexpectedValueException("Invalid application module '$Class': "
                    . sprintf('%s (%s)', 'ender.config.module_incompatible', $Class)),
                'ender.config.absent_module_fixture',
            );
            PHP;
        $Messages = [
            'en' => ['ender.config.module_incompatible' => 'A configured application module is incompatible.'],
            'fr' => ['ender.config.module_incompatible' => 'Un module configuré est incompatible.'],
        ];
        $Generic = [];

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('ender.config.absent_module_fixture');
        $this->CheckNativeMessages(new SplFileInfo('module-fixture.php'), $Source, $Messages, $Generic);
    }

    private function CheckNativeMessages(SplFileInfo $File, string $Source, array $Messages, array &$Generic): int
    {
        $Types = ['Exception', 'RuntimeException', 'InvalidArgumentException', 'LogicException', 'UnexpectedValueException',
            'OutOfBoundsException', 'OutOfRangeException', 'DomainException', 'LengthException', 'BadFunctionCallException',
            'BadMethodCallException', 'OverflowException', 'UnderflowException', 'RangeException', 'ErrorException', 'Error',
            'TypeError', 'ValueError'];
        $Tokens = array_values(array_filter(PhpToken::tokenize($Source), static fn(PhpToken $Token): bool => !$Token->isIgnorable()));
        $OptionalConstructors = 0;
        $Constructors = 0;
        foreach ($Tokens as $Index => $Token) {
            if (!$Token->is(T_NEW) || !in_array($Type = ltrim($Tokens[$Index + 1]->text, '\\'), $Types, true)) { continue; }
            if ($File->getFilename() === 'DevelopmentErrors.php' && $Type === 'ErrorException') {
                $Generic[] = $File->getFilename() . ':' . $Type;
                continue;
            }
            $Location = $File->getPathname() . ':' . $Token->line;
            if (($Tokens[$Index - 1]->text ?? null) === '=' && ($Tokens[$Index - 2]->text ?? null) === '$Exception') {
                ++$OptionalConstructors;
            } else {
                self::assertSame(['ExceptionMessages', '::', 'Attach', '('],
                    array_map(static fn(PhpToken $Part): string => $Part->text, array_slice($Tokens, $Index - 4, 4)), $Location);
            }
            ++$Constructors;
        }
        $Entries = $this->ReadNativeDescriptors($File, $Tokens);
        if ($Constructors === 0 && $Entries === []) { return 0; }
        self::assertCount($Constructors, $Entries, $File->getPathname());
        self::assertSame($OptionalConstructors, count(array_filter($Entries, static fn(array $Entry): bool => $Entry[0] === '$Exception')));
        foreach ($Entries as [, $Key]) {
            self::assertArrayHasKey($Key, $Messages['en']);
            self::assertArrayHasKey($Key, $Messages['fr']);
        }
        return $Constructors;
    }

    /**
     * @param list<PhpToken> $Tokens
     * @return list<array{string, string}>
     */
    private function ReadNativeDescriptors(SplFileInfo $File, array $Tokens): array {

        $Entries = [];
        foreach ($Tokens as $Index => $Token) {
            if (!$Token->is(T_STRING) || $Token->text !== 'ExceptionMessages'
                || ($Tokens[$Index + 1]->text ?? null) !== '::'
                || ($Tokens[$Index + 2]->text ?? null) !== 'Attach'
                || ($Tokens[$Index + 3]->text ?? null) !== '(') {
                continue;
            }

            $Exception = $Tokens[$Index + 4];
            if (!$Exception->is(T_NEW) && $Exception->text !== '$Exception') {
                continue;
            }

            // Find the comma outside the constructor, whose arguments can themselves contain calls.
            $Depth = 0;
            for ($Separator = $Index + 5; isset($Tokens[$Separator]); ++$Separator) {
                $Part = $Tokens[$Separator];
                if ($Depth === 0 && $Part->is([ord(','), ord(')')])) {
                    break;
                }
                $Depth += match ($Part->id) {
                    ord('(') => 1,
                    ord(')') => -1,
                    default => 0,
                };
            }

            $Location = $File->getPathname() . ':' . $Token->line;
            $Literal = $Tokens[$Separator + 1] ?? null;
            $Following = $Tokens[$Separator + 2] ?? null;
            self::assertTrue(
                ($Tokens[$Separator] ?? null)?->is(ord(',')) === true
                    && $Literal?->is(T_CONSTANT_ENCAPSED_STRING) === true
                    && $Following?->is([ord(','), ord(')')]) === true,
                $Location . ' requires a literal catalogue key as its second argument.',
            );
            $Key = substr($Literal->text, 1, -1);
            self::assertMatchesRegularExpression('/\Aender\.[a-z0-9._]+\z/', $Key, $Location);
            $Entries[] = [$Exception->text, $Key];
        }

        return $Entries;
    }

    public function testCausalChainAndDiagnosticsRemainPrivateWhenTranslationFails(): void
    {
        $cause = new LogicException('password=private-value');
        $error = ConfigException::ForPublicMessage('ender.config.json_invalid', 'The JSON configuration is invalid.', 'private path', 12, $cause);
        self::assertSame(12, $error->getCode());
        self::assertSame($cause, $error->getPrevious());
        self::assertSame('private path', $error->getMessage());
        $throwingTranslator = new class implements TranslatorInterface {
            public function Translate(string $Key, array $Parameters = [], ?string $Locale = null, string $Domain = 'messages'): string
            {
                throw new LogicException('second diagnostic');
            }
        };
        $resolver = new ExceptionMessageResolver();
        self::assertSame('The JSON configuration is invalid.', $resolver->Resolve($error, $throwingTranslator, 'fr'));
        self::assertSame('An unexpected error occurred.', $resolver->Resolve($cause, $throwingTranslator, 'fr'));
        $translations = new TextManager();
        ExceptionCatalog::populate($translations);
        try {
            (new DotEnv())->Parse("VALID=1\ninvalid assignment");
            self::fail('Expected a DotEnvException.');
        } catch (DotEnvException $error) {
            self::assertSame('Affectation d’environnement invalide à la ligne 2.', $resolver->Resolve($error, $translations, 'fr'));
        }
    }

    public function testRequestLocalesDoNotLeakAndTranslatedErrorsPreserveProtocol(): void
    {
        $translations = new TextManager();
        ExceptionCatalog::populate($translations);
        $router = new Router();
        $router->Add(['GET'], '/view', static fn () => new \GalacticShrine\Ender\HttpFoundation\Response());
        $kernel = new HttpKernel($router, Translator: $translations, LocaleResolver: static fn (Request $r): string => $r->QueryParameter('lang', 'en'));
        $fr = $kernel->Handle(new Request('POST', '/view', Query: ['lang' => 'fr']));
        self::assertSame(405, $fr->StatusCode);
        self::assertSame('GET, HEAD, OPTIONS', $fr->Header('allow'));
        self::assertSame('Méthode interdite', $fr->Content);
        self::assertSame('en', $kernel->Locale());
        self::assertSame('Not Found', $kernel->Handle(new Request('GET', '/missing'))->Content);
    }

    public function testDistributedMessagesKeepLegacyDomainsAndApplicationPriority(): void
    {
        $texts = new TextManager('en');
        $texts->addText('fr', 'ender.http.not_found', 'Ancienne valeur', 'http');
        ExceptionCatalog::populate($texts, 'json');
        self::assertSame('Page introuvable', $texts->Translate('ender.http.not_found', [], 'fr', 'http'));
        self::assertSame('Page introuvable', $texts->Translate('ender.http.not_found', [], 'fr', 'exceptions'));
        self::assertSame('La commande a échoué.', $texts->Translate('ender.console.command_failed', [], 'fr', 'console'));
        self::assertSame('Une autre requête a modifié ou invalidé la session.',
            $texts->Translate('ender.session.conflict', [], 'fr', 'security'));
        self::assertSame('Not Found', $texts->Translate('ender.http.not_found', [], 'qaa', 'http'));

        withTmp(static function (string $directory) use ($texts): void {
            $path = $directory . '/http.fr.json';
            file_put_contents($path, '{"ender.http.not_found":"Page personnalisée"}');
            $texts->loadFile($path);
            // Expanding the other package locales must not reset an already loaded locale.
            self::assertSame('Page personnalisée', $texts->all()['http']['fr']['ender.http.not_found']);
            self::assertSame('Page personnalisée', $texts->Translate('ender.http.not_found', [], 'fr', 'http'));
        });
    }

    public function testLegacyExceptionCatalogueFilenameKeepsThePublicDomain(): void
    {
        withTmp(static function (string $Directory): void {
            file_put_contents($Directory . '/exception.fr.json', '{"ender.custom.error":"Erreur historique"}');
            $Catalogue = new ExceptionCatalog();
            $Catalogue->loadDirectory($Directory);
            self::assertSame('Erreur historique', $Catalogue->manager()->getText('ender.custom.error', 'fr', 'exceptions'));
        });
    }

    public function testNativeExceptionsRenderInBothLanguagesAndKeepTheOriginalCause(): void
    {
        $catalogue = new ExceptionCatalog();
        $catalogue->loadDirectory(dirname(__DIR__, 2) . '/Php-Ender-ExceptionBundle/Translate');
        $translations = $catalogue->manager();
        ExceptionCatalog::populate($translations);
        $request = new Request('POST', '/json', Body: '{"private-value"');
        try {
            $request->Json();
            self::fail('Expected invalid JSON to throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame(InvalidArgumentException::class, $error::class);
            self::assertSame('Invalid request JSON.', $error->getMessage());
            self::assertInstanceOf(JsonException::class, $error->getPrevious());
            self::assertSame('The request body contains invalid JSON.', $catalogue->render($error, 'en'));
            self::assertSame('Le corps de la requête contient du JSON invalide.', $catalogue->render($error, 'fr'));
        }

        $router = new Router();
        $router->Add(['POST'], '/json', static function () use ($request): Response {
            $request->Json();
            return new Response();
        });
        $router->Add(['GET'], '/external', static function (): never { throw new RuntimeException('external-private-value'); });
        foreach ([
            'en' => ['The request body contains invalid JSON.', 'Internal Server Error'],
            'fr' => ['Le corps de la requête contient du JSON invalide.', 'Erreur interne du serveur'],
        ] as $locale => [$invalid, $generic]) {
            $kernel = new HttpKernel($router, Translator: $translations, Locale: $locale);
            $response = $kernel->Handle($request);
            self::assertSame(500, $response->StatusCode);
            self::assertSame($invalid, $response->Content);
            self::assertSame($generic, $kernel->Handle(new Request('GET', '/external'))->Content);
        }
    }

    public function testConsoleRendersSafeParametersAndKeepsUnknownExceptionsGeneric(): void
    {
        $translations = new TextManager();
        ExceptionCatalog::populate($translations);
        foreach ([
            'en' => ['The temporary message type must contain between 1 and 128 bytes.', 'Command failed.'],
            'fr' => ['Le type de message temporaire doit contenir entre 1 et 128 octets.', 'La commande a échoué.'],
        ] as $locale => [$invalid, $generic]) {
            $command = new class implements CommandInterface {
                public function GetName(): string { return 'verify'; }
                public function GetDescription(): string { return 'Verify input.'; }
                public function Execute(array $Arguments, OutputInterface $Output): int
                {
                    if ($Arguments === ['external']) { throw new RuntimeException('external-private-value'); }
                    (new FlashBag(new Session('translation-test')))->Add(str_repeat('x', 129), 'private-value');
                    return 0;
                }
            };
            $console = new Console(Translator: $translations, Locale: $locale);
            $console->Add($command);
            $output = new BufferedOutput();
            self::assertSame(1, $console->Run(['verify'], $output));
            self::assertSame($invalid, trim($output->GetStderr()));
            $output = new BufferedOutput();
            self::assertSame(1, $console->Run(['verify', 'external'], $output));
            self::assertSame($generic, trim($output->GetStderr()));
        }
    }

    public function testAttachedMetadataIsPrivateToTheExceptionInstance(): void
    {
        $cause = new LogicException('cause');
        $original = new RuntimeException('same diagnostic', 17, $cause);
        $error = ExceptionMessages::Attach($original, 'ender.storage.document_read_failed', 'The document could not be read.');
        self::assertSame($original, $error);
        self::assertSame(17, $error->getCode());
        self::assertSame($cause, $error->getPrevious());
        self::assertSame('The document could not be read.', ExceptionMessages::Find($error)?->Render());
        self::assertNull(ExceptionMessages::Find(new RuntimeException('same diagnostic', 17, $cause)));
        $reference = WeakReference::create($error);
        unset($error, $original);
        self::assertNull($reference->get());
    }

    public function testCataloguedAttachmentsFallBackToTheConfiguredLanguageThenToASafeMessage(): void
    {
        $texts = new TextManager('fr');
        ExceptionCatalog::populate($texts);
        $error = ExceptionMessages::Attach(new LogicException('password=private-value', 71),
            'ender.session.flash_type_invalid', parameters: ['limit' => 128]);
        $resolver = new ExceptionMessageResolver();
        self::assertSame('The temporary message type must contain between 1 and 128 bytes.', $resolver->Resolve($error, $texts, 'en'));
        $french = 'Le type de message temporaire doit contenir entre 1 et 128 octets.';
        self::assertSame($french, $resolver->Resolve($error, $texts, 'fr'));
        self::assertSame($french, $resolver->Resolve($error, $texts, 'qaa'));
        self::assertSame(ExceptionMessages::GENERIC_FALLBACK, $resolver->Resolve($error));
        self::assertSame(ExceptionMessages::GENERIC_FALLBACK, (new ExceptionCatalog())->render($error, 'fr'));
        self::assertSame('password=private-value', $error->getMessage());
        self::assertSame(71, $error->getCode());
    }
}
