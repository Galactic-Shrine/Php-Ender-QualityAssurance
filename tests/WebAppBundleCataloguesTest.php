<?php

declare(strict_types=1);

use GalacticShrine\Ender\TextManager\TextManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebAppBundleCataloguesTest extends TestCase
{
    public static function Formats(): array
    {
        return [['json'], ['yaml'], ['xml'], ['xlf']];
    }

    #[DataProvider('Formats')]
    public function testEachFormatLoadsTheCompleteSelectorCatalogueOnItsOwn(string $Format): void
    {
        $Directory = dirname(__DIR__, 2) . '/Php-Ender-WebAppBundle/Translate';
        $Expected = [];
        foreach (glob($Directory . '/LocaleName.*.json') as $Path) {
            [, $Locale] = explode('.', basename($Path));
            $Expected[$Locale] = json_decode(file_get_contents($Path), true, flags: JSON_THROW_ON_ERROR);
        }

        $Catalogues = new TextManager('en');
        $Catalogues->loadDirectory($Directory, 'LocaleName', $Format);
        // Comparing the decoded maps also checks omissions and preserves parameters byte-for-byte.
        self::assertSame(['LocaleName' => $Expected], $Catalogues->all());
        self::assertSame('Choisir la langue', $Catalogues->getText('locale.selector.title', 'fr', 'LocaleName'));
        self::assertSame('选择语言', $Catalogues->getText('locale.selector.title', 'zh-Hans', 'LocaleName'));
        self::assertSame('選擇語言', $Catalogues->getText('locale.selector.title', 'zh-Hant', 'LocaleName'));

        $Legacy = new TextManager('en');
        $Legacy->loadDirectory($Directory, 'locale-name', $Format, domainAliases: ['LocaleName' => 'locale-name']);
        self::assertSame(['locale-name' => $Expected], $Legacy->all());
    }
}
