<?php

declare(strict_types=1);

use GalacticShrine\Ender\TextManager\Exception\TextManagerException;
use GalacticShrine\Ender\TextManager\Loader\YamlCatalogLoader;
use GalacticShrine\Ender\TextManager\TextManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YamlTranslationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ender-catalogs-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testYamlTextAndIcuRetainTheirDecodedValues(): void
    {
        if (!extension_loaded('yaml') || !extension_loaded('intl')) {
            self::markTestSkipped('Requires optional extensions yaml and intl.');
        }
        file_put_contents($this->directory . '/checkout.ja.yaml', <<<'YAML'
simple: "日本語"
email:
  welcome: |-
    こんにちは {name} *

    Galactic-Shrine
email.explicit: "上\n下"
stars: '*a "b"'
items.count: "{count, plural, other {# 件}}"
YAML);
        file_put_contents($this->directory . '/checkout.en.yml', <<<'YAML'
items.count: "{count, plural, one {# item} other {# items}}"
items.remaining: "{count, plural, one {# left} other {# remaining}}"
YAML);
        $texts = new TextManager('en');
        $texts->loadDirectory($this->directory, 'checkout', 'yml');
        self::assertSame('日本語', $texts->Translate('simple', Locale: 'ja', Domain: 'checkout'));
        self::assertSame("こんにちは Ada *\n\nGalactic-Shrine", $texts->Translate('email.welcome', ['name' => 'Ada'], 'ja', 'checkout'));
        self::assertSame("上\n下", $texts->Translate('email.explicit', Locale: 'ja', Domain: 'checkout'));
        self::assertSame('*a "b"', $texts->Translate('stars', Locale: 'ja', Domain: 'checkout'));
        self::assertSame('{count, plural, other {# 件}}', $texts->getText('items.count', 'ja', 'checkout'));
        self::assertSame('2 件', $texts->Translate('items.count', ['count' => 2], 'ja', 'checkout'));
        self::assertSame('1 item', $texts->Translate('items.count', ['count' => 1], 'en', 'checkout'));
        self::assertSame('2 items', $texts->getText('items.count', 'en', 'checkout', ['count' => 2]));
        self::assertSame('1 left', $texts->Translate('items.remaining', ['count' => 1], 'ja', 'checkout'));
    }

    public static function invalidCatalogs(): iterable
    {
        yield 'duplicate plain key' => ["name: one\nname: two", 'Duplicate YAML translation key name'];
        yield 'duplicate equivalent escaped key' => ['data: {name: one, "n\u0061me": two}', 'Duplicate YAML translation key data.name'];
        yield 'duplicate mapping key' => ["data: {one: first}\ndata: {two: second}", 'Duplicate YAML translation key data'];
        yield 'dotted collision' => ["part.key: one\npart: {key: two}", 'Colliding YAML translation key part.key'];
        yield 'syntax' => ['part: {', 'Invalid YAML translations'];
        yield 'custom scalar' => ['text: !custom foo', 'custom tags'];
        yield 'custom key' => ['!custom text: foo', 'keys must be nonempty strings'];
        yield 'custom mapping' => ['text: !custom {child: foo}', 'custom tags'];
        yield 'custom root' => ['!custom {text: foo}', 'custom tags'];
        yield 'PHP objects' => ['object: !!php/object \'O:8:"stdClass":0:{}\'', 'custom tags'];
        yield 'explicit merge tag' => ["!!merge '<<': [{other: value}]", 'merge tags are unsupported'];
        yield 'scalar incorrectly tagged as mapping' => ['key: !!map value', 'Expected a YAML translation mapping'];
        yield 'directive' => ["%TAG !local! tag:yaml.org,2002:\n---\nname: !local!str text", 'tag directives'];
        yield 'multiple documents' => ["---\nkey: one\n---\nkey: two", 'exactly one YAML translation mapping'];
        yield 'recursive alias' => ['part: &base {key: *base}', 'aliases are unsupported'];
        yield 'alias as a key' => ["&base part: one\n*base: two", 'aliases are unsupported'];
        yield 'alias expansion' => ["first: &first [one, two]\nnext: [*first, *first, *first]", 'aliases are unsupported'];
        yield 'sequence' => ['text: [a, b]', 'must be a string or mapping of strings'];
        yield 'boolean' => ['text: true', 'must be a string or mapping of strings'];
        yield 'number' => ['text: 42', 'must be a string or mapping of strings'];
        yield 'null' => ['text: null', 'must be a string or mapping of strings'];
        yield 'deep mapping' => [str_repeat('{nested: ', 33) . '"leaf"' . str_repeat('}', 33), 'nesting exceeds'];
    }

    #[DataProvider('invalidCatalogs')]
    public function testUnsafeOrInvalidYamlIsRejected(string $yaml, string $reason): void
    {
        if (!extension_loaded('yaml')) {
            self::markTestSkipped('Optional ext-yaml missing.');
        }
        $this->expectException(TextManagerException::class);
        $this->expectExceptionMessage($reason);
        YamlCatalogLoader::parse($yaml, 'fixture.yml');
    }

    public function testLayoutConventionsAndFailedReloadLeavesPreviousCatalogUsable(): void
    {
        if (!extension_loaded('yaml')) {
            self::markTestSkipped('Optional ext-yaml missing.');
        }
        $file = $this->directory . '/en.yaml';
        file_put_contents($file, "\xEF\xBB\xBF---\nlegacy:\n    multiline: |\n        Line\n    styled: !!str 42\n...\n");
        $texts = new TextManager();
        $texts->loadFile($file);
        self::assertSame("Line\n", $texts->Translate('legacy.multiline'));
        self::assertSame('42', $texts->Translate('legacy.styled'));
        file_put_contents($file, "legacy: one\nlegacy: two\n");
        try {
            $texts->loadFile($file);
            self::fail('Duplicate key accepted.');
        } catch (TextManagerException $error) {
            self::assertStringContainsString('Duplicate YAML translation key', $error->getMessage());
        }
        self::assertSame("Line\n", $texts->Translate('legacy.multiline'));
    }

    public function testLegacyFormatsDoNotDependOnYaml(): void
    {
        if (!extension_loaded('dom')) {
            self::markTestSkipped('Requires optional ext-dom for XML and XLIFF.');
        }
        file_put_contents($this->directory . '/en.json', '{"baseline": "JSON {name}"}');
        file_put_contents($this->directory . '/en.xml', '<translations><text key="other.xml">XML</text></translations>');
        file_put_contents($this->directory . '/en.xlf', '<xliff version="1.2"><file><body><trans-unit id="other.xlf"><source>XLIFF</source></trans-unit></body></file></xliff>');
        file_put_contents($this->directory . '/en.xliff', '<xliff version="1.2"><file><body><trans-unit id="other.xliff"><source>XLIFF long</source></trans-unit></body></file></xliff>');
        $texts = new TextManager();
        $texts->loadDirectory($this->directory);
        self::assertSame('JSON Ada', $texts->Translate('baseline', ['name' => 'Ada']));
        self::assertSame('XML', $texts->Translate('other.xml'));
        self::assertSame('XLIFF', $texts->Translate('other.xlf'));
        self::assertSame('XLIFF long', $texts->Translate('other.xliff'));
    }

    public function testYamlRequiresTheExtensionOnlyWhenRequested(): void
    {
        if (extension_loaded('yaml')) {
            self::markTestSkipped('Run in a PHP process without optional ext-yaml.');
        }
        $file = $this->directory . '/en.yml';
        file_put_contents($file, 'message: "Hello"');
        $this->expectExceptionMessage('YAML translation catalogs require ext-yaml');
        (new TextManager())->loadFile($file);
    }

    public function testUnsafeNativeDecoderSettingsAreRejected(): void
    {
        if (!extension_loaded('yaml')) {
            self::markTestSkipped('Optional ext-yaml missing.');
        }
        $previous = ini_set('yaml.decode_php', '1');
        try {
            $this->expectExceptionMessage('yaml.decode_php must be disabled');
            YamlCatalogLoader::parse('text: "Hello"', 'fixture.yaml');
        } finally {
            ini_set('yaml.decode_php', $previous);
        }
    }
}
