<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class PublicErrorPagesArchiveTest extends TestCase
{
    public function testComposerArchiveContainsUsableViewsAndKeepsTheLastResort(): void
    {
        $Composer = getenv('ENDER_TEST_COMPOSER_PHAR');
        if ($Composer === false || !is_file($Composer)) {
            self::markTestSkipped('Set ENDER_TEST_COMPOSER_PHAR to validate the package archive.');
        }

        withTmp(function (string $Root) use ($Composer): void {
            $Package = dirname(__DIR__, 2) . '/Php-Ender-WebAppBundle';
            $Environment = getenv();
            $Environment['COMPOSER_HOME'] = $Root . '/composer-home';
            $Environment['COMPOSER_DISABLE_NETWORK'] = '1';
            $this->RunProcess([$Composer, 'archive', '--format=tar', '--dir=' . $Root,
                '--file=webapp-bundle', '--no-plugins', '--no-scripts', '--no-interaction', '--no-ansi'],
                $Package, $Root, $Environment);
            $Archive = new PharData($Root . '/webapp-bundle.tar');
            $Manifest = json_decode($Archive['composer.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('src/', $Manifest['autoload']['psr-4']['GalacticShrine\\Ender\\WebAppBundle\\']);
            foreach (['LocaleSelector', 'PublicErrorPages', 'WebAppFactory', 'WebApplication'] as $Class) {
                self::assertTrue(isset($Archive['src/' . $Class . '.php']), $Class);
                self::assertFalse(isset($Archive[$Class . '.php']), $Class);
            }
            self::assertTrue(isset($Archive['Templates/LanguageSelector/selector.odyssey']));
            self::assertFalse(isset($Archive['resources/language-selector/selector.odyssey']));
            $Views = glob($Package . '/Templates/Errors/*.odyssey');
            foreach ($Views as $View) {
                $Name = basename($View);
                self::assertTrue(isset($Archive['Templates/Errors/' . $Name]), $Name);
                self::assertFalse(isset($Archive['templates/errors/' . strtolower($Name)]), $Name);
            }
            foreach (glob($Package . '/Translate/*') as $Catalogue) {
                $Name = basename($Catalogue);
                self::assertMatchesRegularExpression('/\ALocaleName\.[A-Za-z0-9-]+\.(json|yaml|xml|xlf)\z/', $Name);
                self::assertTrue(isset($Archive['Translate/' . $Name]), $Name);
                self::assertFalse(isset($Archive['Translate/localename' . substr($Name, strlen('LocaleName'))]), $Name);
                self::assertSame(file_get_contents($Catalogue), $Archive['Translate/' . $Name]->getContent(), $Name);
            }
            $Archive->extractTo($Root . '/bundle');
            unset($Archive);

            $Runner = $Root . '/render.php';
            file_put_contents($Runner, <<<'PHP'
<?php
use GalacticShrine\Ender\HttpFoundation\{HttpException, Request};
use GalacticShrine\Ender\WebAppBundle\WebAppFactory;

[$Script, $Autoload, $Bundle, $Project] = $argv;
$Loader = require $Autoload;
$Manifest = json_decode(file_get_contents($Bundle . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($Manifest['autoload']['psr-4'] as $Prefix => $Path) {
    $Loader->setPsr4($Prefix, $Bundle . '/' . $Path);
}

$App = WebAppFactory::Create($Project, $Project . '/Templates', LoadDotEnv: false);
$App->EnablePublicErrorPages();
$App->Router()->Add(['GET'], '/unavailable', static fn () => throw new HttpException(503,
    'private upstream information', Headers: ['Retry-After' => '90']));
$App->Router()->Add(['GET'], '/unassigned', static fn () => throw new HttpException(509));
$Render = static fn (string $Path) => $App->Handle(new Request('GET', $Path, ['accept' => 'text/html']));

try {
    $Dedicated = $Render('/missing');
    $Generic = $Render('/unassigned');
    file_put_contents($Bundle . '/Templates/Errors/404.odyssey', '{{ private_dedicated_value }}');
    $AfterDedicatedFailure = $Render('/missing');
    file_put_contents($Bundle . '/Templates/Errors/503.odyssey', '{{ private_dedicated_value }}');
    file_put_contents($Bundle . '/Templates/Errors/Default.odyssey', '{{ private_generic_value }}');
    echo json_encode([$Dedicated, $Generic, $AfterDedicatedFailure, $Render('/missing'), $Render('/unavailable')], JSON_THROW_ON_ERROR);
} finally {
    $App->Terminate();
}
PHP);
            $Output = $this->RunProcess([$Runner, dirname(__DIR__) . '/vendor/autoload.php', $Root . '/bundle', $Root], $Root, $Root);
            [$Dedicated, $Generic, $AfterDedicatedFailure, $Minimal404, $Minimal503] = json_decode($Output, true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString('data-ender-error="404"', $Dedicated['Content']);
            self::assertSame(404, $Dedicated['StatusCode']);
            self::assertStringContainsString('data-ender-error="default"', $Generic['Content']);
            self::assertSame(509, $Generic['StatusCode']);
            self::assertStringContainsString('<h1>509 · Internal Server Error</h1>', $Generic['Content']);
            self::assertStringContainsString('data-ender-error="default"', $AfterDedicatedFailure['Content']);
            self::assertSame(404, $AfterDedicatedFailure['StatusCode']);
            self::assertSame(404, $Minimal404['StatusCode']);
            self::assertStringContainsString('<h1>404 · Not Found</h1>', $Minimal404['Content']);
            self::assertSame(503, $Minimal503['StatusCode']);
            self::assertStringContainsString('<h1>503 · Internal Server Error</h1>', $Minimal503['Content']);
            self::assertSame('90', $Minimal503['Headers']['Retry-After']);
            self::assertSame('text/html; charset=UTF-8', $Minimal503['Headers']['content-type']);
            self::assertStringNotContainsString('data-ender-error', $Minimal404['Content']);
            self::assertStringNotContainsString('data-ender-error', $Minimal503['Content']);
            self::assertStringNotContainsString('private_', $Output);
            self::assertStringNotContainsString('private upstream information', $Output);
        });
    }

    private function RunProcess(array $Arguments, string $WorkDirectory, string $LogDirectory, ?array $Environment = null): string
    {
        $Log = $LogDirectory . '/process.log';
        $Process = proc_open([PHP_BINARY, ...$Arguments], [
            0 => ['pipe', 'r'], 1 => ['file', $Log, 'w'], 2 => ['redirect', 1],
        ], $Pipes, $WorkDirectory, $Environment);
        self::assertIsResource($Process);
        fclose($Pipes[0]);
        $Code = proc_close($Process);
        $Output = file_get_contents($Log);
        self::assertSame(0, $Code, $Output);
        return $Output;
    }
}
