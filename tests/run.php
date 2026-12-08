<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GalacticShrine\Ender\Config\ConfigRepository;
use GalacticShrine\Ender\Config\Exception\ConfigException;
use GalacticShrine\Ender\Config\Storage\FileConfigStore;
use GalacticShrine\Ender\Config\Storage\MemoryConfigStore;
use GalacticShrine\Ender\ExceptionBundle\Exception\LocalizedException;
use GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog;
use GalacticShrine\Ender\TextManager\Exception\TextManagerException;
use GalacticShrine\Ender\TextManager\TextManager;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity);
});

$success = 0;
$failed = 0;
$skipped = 0;

class SkippedTest extends RuntimeException {}

function skip(string $reason): never
{
    throw new SkippedTest($reason);
}

function check(bool $result, string $message = 'Check failed'): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function same(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ' but received ' . var_export($actual, true));
    }
}

/** @param class-string<Throwable> $expected */
function throws(string $expected, Closure $callback): void
{
    try {
        $callback();
    } catch (Throwable $caught) {
        if ($caught instanceof $expected) {
            return;
        }
        throw new RuntimeException('Expected ' . $expected . ', got ' . get_class($caught) . ': ' . $caught->getMessage(), 0, $caught);
    }
    throw new RuntimeException('Expected exception ' . $expected . ' but none was thrown.');
}

function sampleDir(): string
{
    return dirname(__DIR__) . '/packages/text-manager/resources';
}

function withTmp(Closure $callback): void
{
    $dir = sys_get_temp_dir() . '/ender-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        $callback($dir);
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}

function trial(string $name, Closure $run): void
{
    global $success, $failed, $skipped;
    try {
        $run();
        ++$success;
        echo "OK   {$name}\n";
    } catch (SkippedTest $skip) {
        ++$skipped;
        echo "SKIP {$name}: {$skip->getMessage()}\n";
    } catch (Throwable $error) {
        ++$failed;
        echo "FAIL {$name}: ", get_class($error), ': ', $error->getMessage(), "\n";
    }
}

trial('TextManager add/get and placeholders', static function (): void {
    $texts = new TextManager('en');
    $texts->addText('en', 'User.Greeting', 'Hello {name}!');
    $texts->addText('fr', 'User.Greeting', 'Salut {name}!');
    same($texts->getText('User.Greeting', 'fr', null, ['name' => 'James']), 'Salut James!');
    same($texts->getText('User.Greeting', 'de', null, ['name' => 'James']), 'Hello James!');
    same($texts->getText('Unknown', 'fr'), 'Text not found');
    check($texts->hasText('User.Greeting', 'en'));
    check(!$texts->hasText('User.Greeting', 'de'));
});

trial('TextManager language/key validation', static function (): void {
    $texts = new TextManager();
    foreach (['EN', 'eng', 'zh_hans', 'en_US', '1e'] as $invalid) {
        throws(TextManagerException::class, static fn () => $texts->addText($invalid, 'Hello', 'x'));
    }
    foreach (['hello', 'A b', 'A-number', 'A1', 'A.', 'A..B'] as $invalid) {
        throws(TextManagerException::class, static fn () => $texts->addText('en', $invalid, 'x'));
    }
    throws(TextManagerException::class, static fn () => $texts->addText('en', 'Hello', 'x', '../private'));
    throws(TextManagerException::class, static fn () => $texts->getText('Hello', 'en', null, ['danger' => []]));
});

trial('TextManager read en.json and fr.json from directory', static function (): void {
    $texts = new TextManager();
    $texts->loadFiles(sampleDir());
    same($texts->getText('Welcome', 'fr'), 'Bienvenue dans Ender !');
    same($texts->getText('Welcome', 'de'), 'Welcome to Ender!');
});

trial('TextManager domains do not overwrite each other', static function (): void {
    withTmp(static function (string $dir): void {
        mkdir($dir . '/TextManager');
        file_put_contents($dir . '/TextManager/en.json', '{"Welcome":"default"}');
        file_put_contents($dir . '/TextManager/checkout.en.json', '{"Welcome":"checkout"}');
        file_put_contents($dir . '/TextManager/checkout.fr.json', '{"Welcome":"panier"}');
        $texts = new TextManager();
        $texts->loadFiles($dir);
        same($texts->getText('Welcome', 'en'), 'default');
        same($texts->getText('Welcome', 'en', 'checkout'), 'checkout');
        same($texts->getText('Welcome', 'de', 'checkout'), 'checkout');
        same($texts->getText('Welcome', 'fr', 'checkout'), 'panier');
        throws(TextManagerException::class, static fn () => $texts->loadFiles($dir, 'missing'));
    });
});

trial('TextManager rejects malformed JSON and validates atomically', static function (): void {
    withTmp(static function (string $dir): void {
        $file = $dir . '/en.json';
        file_put_contents($file, '{bad');
        $texts = new TextManager();
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
        file_put_contents($file, '{"Valid":"okay", "invalid":"bad"}');
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
        check(!$texts->hasText('Valid', 'en'));
        file_put_contents($file, '{"Valid":"updated"}');
        $texts->loadFile($file);
        same($texts->getText('Valid', 'en'), 'updated');
        file_put_contents($file, '{"Valid":"new value"}');
        $texts->loadFile($file);
        same($texts->getText('Valid', 'en'), 'new value');
    });
});

trial('TextManager legacy namespace aliases', static function (): void {
    $legacy = new \Ender\TextManager\TextManager();
    $legacy->addText('en', 'Hello', 'hello');
    same($legacy->getText('Hello', 'en'), 'hello');
    throws(\Ender\TextManager\Exception\TextManagerException::class, static fn () => $legacy->addText('ENG', 'Hello', 'invalid'));
});

trial('TextManager XML and XLIFF conditional support', static function (): void {
    $texts = new TextManager();
    if (!class_exists(DOMDocument::class)) {
        skip("ext-dom is not installed; format parser cannot run");
    }
    $texts->loadFile(sampleDir() . '/TextManager/en.xml');
    same($texts->getText('Welcome', 'en'), 'Welcome to Ender!');
    $texts->loadFile(sampleDir() . '/TextManager/news.en.xlf');
    $texts->loadFile(sampleDir() . '/TextManager/news.fr.xliff');
    same($texts->getText('News.Title', 'fr', 'news'), 'Dernieres nouvelles');
    same($texts->getText('News.Title', 'de', 'news'), 'Latest news');
    withTmp(static function (string $dir) use ($texts): void {
        $file = $dir . '/en.xml';
        file_put_contents($file, '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><translations><text key="Foo">&xxe;</text></translations>');
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
    });
});

trial('Missing XML/YAML extensions produce clear errors', static function (): void {
    if (!class_exists(DOMDocument::class)) {
        throws(TextManagerException::class, static fn () => (new TextManager())->loadFile(sampleDir() . '/TextManager/en.xml'));
        withTmp(static function (string $dir): void {
            throws(ConfigException::class, static fn () => (new FileConfigStore($dir . '/app.xml'))->write(['app' => 'Ender']));
        });
    }
    if (!function_exists('yaml_parse')) {
        withTmp(static function (string $dir): void {
            throws(ConfigException::class, static fn () => (new FileConfigStore($dir . '/app.yaml'))->write(['app' => 'Ender']));
        });
    }
});

trial('ConfigRepository nested paths, merge and list replacement', static function (): void {
    $config = new ConfigRepository(['app' => ['name' => 'Ender', 'debug' => false], 'ports' => [80, 443]]);
    check($config->has('app.debug'));
    same($config->get('app.debug'), false);
    same($config->get('not.found', 42), 42);
    $config->merge(['app' => ['debug' => true], 'ports' => [8080]]);
    same($config->get('app.name'), 'Ender');
    same($config->get('app.debug'), true);
    same($config->get('ports'), [8080]);
    $config->set('app.url', 'https://example.invalid');
    same($config->get('app.url'), 'https://example.invalid');
    $config->remove('app.url');
    check(!$config->has('app.url'));
    throws(ConfigException::class, static fn () => $config->set('bad..path', 'x'));
    throws(ConfigException::class, static fn () => $config->set('bad', new stdClass()));
});

trial('ConfigRepository memory store', static function (): void {
    $storage = new MemoryConfigStore();
    $repository = new ConfigRepository(['app' => ['name' => 'Ender']]);
    $repository->save($storage);
    $other = new ConfigRepository();
    $other->load($storage);
    same($other->get('app.name'), 'Ender');
});

trial('ConfigFileStore JSON and PHP read/write roundtrips', static function (): void {
    withTmp(static function (string $dir): void {
        $values = ['app' => ['name' => 'Ender', 'debug' => false, 'limit' => 0, 'nullable' => null, 'paths' => ['a', 'b']]];
        foreach (['json', 'php'] as $ext) {
            $store = new FileConfigStore($dir . '/app.' . $ext);
            same($store->read(), []);
            $store->write($values);
            same($store->read(), $values);
        }
        file_put_contents($dir . '/bad.json', '{bad');
        throws(ConfigException::class, static fn () => (new FileConfigStore($dir . '/bad.json'))->read());
    });
});

trial('ConfigFileStore YAML optional support', static function (): void {
    if (!function_exists('yaml_parse')) {
        skip("ext-yaml is not installed");
    }
    withTmp(static function (string $dir): void {
        $store = new FileConfigStore($dir . '/config.yaml');
        $store->write(['app' => ['debug' => true]]);
        same($store->read(), ['app' => ['debug' => true]]);
    });
});

trial('ConfigFileStore XML optional support', static function (): void {
    if (!class_exists(DOMDocument::class)) {
        skip("ext-dom is not installed");
    }
    withTmp(static function (string $dir): void {
        $store = new FileConfigStore($dir . '/app.xml');
        $values = ['app' => ['name' => 'Ender', 'debug' => false, 'ports' => [80, 443], 'none' => null]];
        $store->write($values);
        same($store->read(), $values);
        file_put_contents($dir . '/app.xml', '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><configuration><entry key="a" type="string">&xxe;</entry></configuration>');
        throws(ConfigException::class, static fn () => $store->read());
    });
});

trial('ExceptionCatalog translation, parameters and fallback', static function (): void {
    $catalog = new ExceptionCatalog();
    $catalog->loadDirectory(dirname(__DIR__) . '/packages/exception-bundle/resources/TranslateException');
    same($catalog->render(new LocalizedException('Error.NotFound'), 'fr'), 'La ressource demandée est introuvable.');
    same($catalog->render(new LocalizedException('Error.InvalidArgument', ['name' => 'page']), 'fr'), 'Argument invalide : page.');
    same($catalog->render(new LocalizedException('Error.NotFound'), 'de'), 'The requested resource was not found.');
    same($catalog->render(new LocalizedException('Error.Missing'), 'fr'), 'Une erreur inattendue est survenue.');
});

trial('Package manifests: PHP 8.4 and no Symfony/Twig', static function (): void {
    foreach (glob(dirname(__DIR__) . '/packages/*/composer.json') ?: [] as $file) {
        $manifest = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        same($manifest['require']['php'], '^8.4');
        foreach (array_keys($manifest['require']) as $name) {
            check(!str_starts_with($name, 'symfony/'), 'Forbidden Symfony dependency in ' . $file);
            check($name !== 'twig/twig', 'Forbidden Twig dependency in ' . $file);
        }
        check(isset($manifest['autoload']['psr-4']));
    }
});

$total = $success + $failed + $skipped;
echo "\nResults: {$success} passed, {$skipped} skipped, {$failed} failed ({$total} checks).\n";
exit($failed > 0 ? 1 : 0);
