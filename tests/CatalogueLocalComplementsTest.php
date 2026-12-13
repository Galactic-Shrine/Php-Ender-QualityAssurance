<?php

declare(strict_types=1);

use GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\LocaleSelector;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\ArrayLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogueLocalComplementsTest extends TestCase
{
    private const LOCALES = [
        'dz' => [
            'Tibetan', 'ltr', 'རྫོང་ཁ', 'ཁ་བསྡམས།', 'Nora ལགས། ཀུ་ཟུ་བཟང་པོ།',
            'ender.error.generic', 'རེ་བ་མེད་པའི་འཛོལ་བ་ཅིག་བྱུང་ཡི།', 'ཨིང་ལིཤ་ཁ',
        ],
        'dv' => [
            'Thaana', 'rtl', 'ދިވެހިބަސް', 'ބަންދުކުރައްވާ', 'މަރުޙަބާ، Nora!',
            'ender.http.internal_server_error', 'ސާރވާރގެ އެތެރޭގެ ކުށެއް', 'އިނގިރޭސި',
        ],
        'tg' => [
            'Cyrillic', 'ltr', 'тоҷикӣ', 'Пӯшидан', 'Салом, Nora!',
            'ender.error.generic', 'Хатои ғайричашмдошт рух дод.', 'англисӣ',
        ],
        'tk' => [
            'Latin', 'ltr', 'Türkmençe', 'Ýap', 'Salam, Nora!',
            'ender.error.generic', 'Garaşylmadyk ýalňyşlyk ýüze çykdy.', 'iňlis dili',
        ],
    ];

    public static function Formats(): iterable
    {
        foreach (['json', 'yaml', 'xml', 'xlf'] as $Format) {
            yield $Format => [$Format];
        }
    }

    #[DataProvider('Formats')]
    public function testThePilotLoadsFromEachRepresentationAndMissingKeysStillFallBack(string $Format): void
    {
        $Root = dirname(__DIR__, 2);
        $Texts = new TextManager('en');
        ExceptionCatalog::populate($Texts, $Format);
        $Fallback = 'ender.storage.write_requires_independent_operation';

        foreach (self::LOCALES as $Locale => [$Script, , , $Close, $Greeting, $Key, $Error]) {
            $Texts->loadFile("$Root/Php-Ender-WebAppBundle/Translate/LocaleName.$Locale.$Format");
            $Texts->loadFile("$Root/Php-Ender-TextManager/Translate/Message.$Locale.$Format");
            self::assertSame($Close, $Texts->Translate('locale.selector.close', [], $Locale, 'LocaleName'));
            self::assertSame($Greeting, $Texts->Translate('User.Greeting', ['name' => 'Nora'], $Locale, 'Message'));
            self::assertTrue($Texts->hasText($Key, $Locale, 'exceptions'));
            self::assertSame($Error, $Texts->Translate($Key, [], $Locale, 'exceptions'));
            self::assertMatchesRegularExpression('/\p{' . $Script . '}/u', $Error);
            self::assertFalse($Texts->hasText($Fallback, $Locale, 'exceptions'));
            self::assertSame('Document storage cannot write within an existing operation.',
                $Texts->Translate($Fallback, [], $Locale, 'exceptions'));
        }
    }

    public function testOdysseyIsolatesEachNativeLanguageLabelInTheSelector(): void
    {
        $Languages = [['code' => 'en', 'label' => 'English', 'direction' => 'ltr']];
        foreach (self::LOCALES as $Locale => [, $Direction, $Name]) {
            $Languages[] = ['code' => $Locale, 'label' => $Name, 'direction' => $Direction];
        }
        $Selector = new LocaleSelector($Languages,
            static fn () => new SessionManager(new InMemorySessionStorage()), 'ender_test_locale', false);
        foreach (self::LOCALES as $Locale => [, $Direction, $Name, $Close, , , , $EnglishName]) {
            $Odyssey = new Environment(new ArrayLoader(['test.odyssey' => '{{ locale | language_selector }}']));
            $Page = $Selector->Handle(new Request('GET', '/'), $Odyssey,
                static fn () => new Response($Odyssey->Render('test.odyssey', ['locale' => $Locale])));
            self::assertStringContainsString(' (<bdi lang="' . $Locale . '" dir="' . $Direction . '">'
                . $Name . '</bdi>)', $Page->Content);
            self::assertStringContainsString($EnglishName . ' (<bdi lang="en" dir="ltr">English</bdi>)', $Page->Content);
            self::assertStringContainsString($Close, $Page->Content);
        }
    }
}
