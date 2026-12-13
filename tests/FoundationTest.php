<?php

declare(strict_types=1);


use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\same;
use function GalacticShrine\Ender\Tests\Support\check;
use function GalacticShrine\Ender\Tests\Support\throws;
use function GalacticShrine\Ender\Tests\Support\sampleDir;
use function GalacticShrine\Ender\Tests\Support\withTmp;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use GalacticShrine\Ender\Config\ConfigRepository;
use GalacticShrine\Ender\Config\Exception\ConfigException;
use GalacticShrine\Ender\Config\Storage\FileConfigStore;
use GalacticShrine\Ender\Config\Storage\MemoryConfigStore;
use GalacticShrine\Ender\ExceptionBundle\Exception\LocalizedException;
use GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog;
use GalacticShrine\Ender\TextManager\Exception\TextManagerException;
use GalacticShrine\Ender\TextManager\TextManager;

final class FoundationTest extends TestCase
{
    /** TextManager add/get and placeholders */
    public function test01TextManagerAddGetAndPlaceholders(): void
    {
    $texts = new TextManager('en');
    $texts->addText('en', 'User.Greeting', 'Hello {name}!');
    $texts->addText('fr', 'User.Greeting', 'Salut {name}!');
    same($texts->getText('User.Greeting', 'fr', null, ['name' => 'James']), 'Salut James!');
    same($texts->getText('User.Greeting', 'de', null, ['name' => 'James']), 'Hello James!');
    same($texts->getText('Unknown', 'fr'), 'Text not found');
    check($texts->hasText('User.Greeting', 'en'));
    check(!$texts->hasText('User.Greeting', 'de'));
    }

    /** TextManager language/key validation */
    public function test02TextManagerLanguageKeyValidation(): void
    {
    $texts = new TextManager();
    foreach (['e', 'en/US', 'zh--Hans', 'en-US-GB', '1e'] as $invalid) {
        throws(TextManagerException::class, static fn () => $texts->addText($invalid, 'Hello', 'x'));
    }
    foreach (['A b', 'A-number', 'A.', 'A..B'] as $invalid) {
        throws(TextManagerException::class, static fn () => $texts->addText('en', $invalid, 'x'));
    }
    throws(TextManagerException::class, static fn () => $texts->addText('en', 'Hello', 'x', '../private'));
    throws(TextManagerException::class, static fn () => $texts->getText('Hello', 'en', null, ['danger' => []]));
    }

    /** TextManager read en.json and fr.json from directory */
    public function test03TextManagerReadEnJsonAndFrJsonFromDirectory(): void
    {
    $texts = new TextManager();
    $texts->loadFiles(sampleDir());
    same($texts->getText('Welcome', 'fr'), 'Bienvenue dans Ender !');
    same($texts->getText('Welcome', 'qaa'), 'Welcome to Ender!');
    }

    /** TextManager domains do not overwrite each other */
    public function test04TextManagerDomainsDoNotOverwriteEachOther(): void
    {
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
    }

    /** TextManager rejects malformed JSON and validates atomically */
    public function test05TextManagerRejectsMalformedJSONAndValidatesAtomically(): void
    {
    withTmp(static function (string $dir): void {
        $file = $dir . '/en.json';
        file_put_contents($file, '{bad');
        $texts = new TextManager();
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
        file_put_contents($file, '{"Valid":"okay", "invalid..key":"bad"}');
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
        check(!$texts->hasText('Valid', 'en'));
        file_put_contents($file, '{"Valid":"updated"}');
        $texts->loadFile($file);
        same($texts->getText('Valid', 'en'), 'updated');
        file_put_contents($file, '{"Valid":"new value"}');
        $texts->loadFile($file);
        same($texts->getText('Valid', 'en'), 'new value');
    });
    }

    /** TextManager XML and XLIFF conditional support */
    public function test06TextManagerXMLAndXLIFFConditionalSupport(): void
    {
    $texts = new TextManager();
    if (!class_exists(DOMDocument::class)) {
        $this->markTestSkipped("ext-dom is not installed; format parser cannot run");
    }
    $texts->loadFile(sampleDir() . '/Translate/Message.en.xml', domain: TextManager::DEFAULT_DOMAIN);
    same($texts->getText('Welcome', 'en'), 'Welcome to Ender!');
    $texts->loadFile(sampleDir() . '/Translate/News.en.xlf', domain: 'news');
    $texts->loadFile(sampleDir() . '/Translate/News.fr.xliff', domain: 'news');
    same($texts->getText('News.Title', 'fr', 'news'), 'Dernieres nouvelles');
    same($texts->getText('News.Title', 'de', 'news'), 'Latest news');
    $legacy = new TextManager('en');
    $legacy->loadFiles(sampleDir(), 'news', 'xlf');
    same($legacy->getText('News.Title', 'en', 'news'), 'Latest news');
    withTmp(static function (string $dir) use ($texts): void {
        $file = $dir . '/en.xml';
        file_put_contents($file, '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><translations><text key="Foo">&xxe;</text></translations>');
        throws(TextManagerException::class, static fn () => $texts->loadFile($file));
    });
    }

    /** Missing XML/YAML extensions produce clear errors */
    public function test07MissingXMLYAMLExtensionsProduceClearErrors(): void
    {
    if (class_exists(DOMDocument::class) && function_exists('yaml_parse')) {
        $this->markTestSkipped('Absence-only test: both XML and YAML extensions are installed.');
    }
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
    }

    /** ConfigRepository nested paths, merge and list replacement */
    public function test08ConfigRepositoryNestedPathsMergeAndListReplacement(): void
    {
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
    }

    /** ConfigRepository memory store */
    public function test09ConfigRepositoryMemoryStore(): void
    {
    $storage = new MemoryConfigStore();
    $repository = new ConfigRepository(['app' => ['name' => 'Ender']]);
    $repository->save($storage);
    $other = new ConfigRepository();
    $other->load($storage);
    same($other->get('app.name'), 'Ender');
    }

    /** ConfigFileStore JSON and PHP read/write roundtrips */
    public function test10ConfigFileStoreJSONAndPHPReadWriteRoundtrips(): void
    {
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
    }

    /** ConfigFileStore YAML optional support */
    public function test11ConfigFileStoreYAMLOptionalSupport(): void
    {
    if (!function_exists('yaml_parse')) {
        $this->markTestSkipped("ext-yaml is not installed");
    }
    withTmp(static function (string $dir): void {
        $store = new FileConfigStore($dir . '/config.yaml');
        $store->write(['app' => ['debug' => true]]);
        same($store->read(), ['app' => ['debug' => true]]);
    });
    }

    /** ConfigFileStore XML optional support */
    public function test12ConfigFileStoreXMLOptionalSupport(): void
    {
    if (!class_exists(DOMDocument::class)) {
        $this->markTestSkipped("ext-dom is not installed");
    }
    withTmp(static function (string $dir): void {
        $store = new FileConfigStore($dir . '/app.xml');
        $values = ['app' => ['name' => 'Ender', 'debug' => false, 'ports' => [80, 443], 'none' => null]];
        $store->write($values);
        same($store->read(), $values);
        file_put_contents($dir . '/app.xml', '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><configuration><entry key="a" type="string">&xxe;</entry></configuration>');
        throws(ConfigException::class, static fn () => $store->read());
    });
    }

    /** ExceptionCatalog translation, parameters and fallback */
    public function test13ExceptionCatalogTranslationParametersAndFallback(): void
    {
    $catalog = new ExceptionCatalog();
    $catalog->loadDirectory(dirname(__DIR__) . '/../Php-Ender-ExceptionBundle/Translate');
    same($catalog->render(new LocalizedException('Error.NotFound'), 'fr'), 'La ressource demandée est introuvable.');
    same($catalog->render(new LocalizedException('Error.InvalidArgument', ['name' => 'page']), 'fr'), 'Argument invalide : page.');
    same($catalog->render(new LocalizedException('Error.NotFound'), 'qaa'), 'The requested resource was not found.');
    same($catalog->render(new LocalizedException('Error.Missing'), 'fr'), 'Une erreur inattendue est survenue.');
    }

    /** Package manifests: PHP 8.4 and no Symfony/Twig */
    public function test14PackageManifestsPHP84AndNoSymfonyTwig(): void
    {
    foreach (EnderPackageManifests() as $file) {
        $manifest = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        same($manifest['require']['php'], '^8.4');
        foreach (array_keys($manifest['require']) as $name) {
            check(!str_starts_with($name, 'symfony/'), 'Forbidden Symfony dependency in ' . $file);
            check($name !== 'twig/twig', 'Forbidden Twig dependency in ' . $file);
        }
        if (in_array($manifest['name'], ['ender/recipes-official', 'ender/recipes-contrib'], true)) {
            check(is_file(dirname($file) . '/catalog.json') && !isset($manifest['autoload']));
        } elseif (($manifest['type'] ?? 'library') !== 'metapackage') { check(isset($manifest['autoload']['psr-4'])); }
    }
    }

}
