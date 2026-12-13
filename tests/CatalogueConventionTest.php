<?php
declare(strict_types=1);

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\LocaleSelector;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\ArrayLoader;
use PHPUnit\Framework\TestCase;

final class CatalogueConventionTest extends TestCase
{
    private const WAVE = ['ar', 'en', 'es', 'fr', 'he', 'it', 'ja', 'ko', 'pt', 'tr', 'zh-Hans', 'zh-Hant'];

    public function testTheFirstWavePreservesAllKeysParametersAndRepresentations(): void
    {
        $inventory = json_decode(file_get_contents(dirname(__DIR__, 2) . '/Php-Ender-Workspace/projects.json'),
            true, flags: JSON_THROW_ON_ERROR);
        $corpus = 0;
        $packages = 0;
        $publicOwners = [];
        $waveCoverage = array_fill_keys(self::WAVE, 0);
        foreach ($inventory['projects'] as $project) {
            if (!str_starts_with($project['name'], 'ender/')) {
                continue;
            }
            $directory = dirname(__DIR__, 2) . '/' . $project['directory'] . '/Translate';
            $files = glob($directory . '/*') ?: [];
            if ($files === []) {
                continue;
            }
            ++$packages;
            $catalogues = [];
            $domainPattern = $project['kind'] === 'package' ? '[A-Z][A-Za-z0-9]*' : '[A-Za-z][A-Za-z0-9-]*';
            foreach ($files as $file) {
                self::assertMatchesRegularExpression('/\A' . $domainPattern . '\.([A-Za-z0-9-]+)\.(json|yaml|xml|xlf|xliff)\z/D', basename($file));
                [$domain, $locale, $format] = explode('.', basename($file));
                self::assertSame($locale, TextManager::normalizeLanguage($locale));
                $loader = new TextManager();
                $loader->loadFile($file);
                $catalogues[$domain][$locale][$format === 'xliff' ? 'xlf' : $format] = $loader->all()[$domain][$locale];
            }
            foreach ($catalogues as $domain => $locales) {
                $english = $locales['en'];
                $reference = reset($english);
                $corpus += count($reference);
                if ($domain === 'PublicException' || ($domain === 'Exception' && $project['name'] === 'ender/exception-bundle')) {
                    foreach (array_keys($reference) as $key) {
                        self::assertArrayNotHasKey($key, $publicOwners, $project['name'] . '/' . $key);
                        $publicOwners[$key] = $project['name'];
                    }
                }
                if ($project['kind'] === 'package') {
                    self::assertEqualsCanonicalizing(['json', 'yaml', 'xml', 'xlf'], array_keys($english), $project['name'] . '/' . $domain);
                }
                foreach ($locales as $locale => $representations) {
                    $label = $project['name'] . '/' . $domain . '/' . $locale;
                    self::assertEqualsCanonicalizing(array_keys($english), array_keys($representations), $label);
                    $sameLocale = reset($representations);
                    foreach ($representations as $representation) {
                        self::assertSame($sameLocale, $representation, $label);
                    }
                    foreach ($sameLocale as $key => $text) {
                        self::assertArrayHasKey($key, $reference, $label);
                        $fixedTitle = $key === 'app.title' && in_array($project['name'],
                            ['ender/demo-mysql', 'ender/demo-sqlite'], true);
                        if (!in_array($locale, self::WAVE, true) && !$fixedTitle) {
                            self::assertNotSame($reference[$key], $text, $label . '/' . $key);
                        }
                        preg_match_all('/\{([A-Za-z][A-Za-z0-9_]*)\}/', $reference[$key], $expected);
                        preg_match_all('/\{([A-Za-z][A-Za-z0-9_]*)\}/', $text, $actual);
                        self::assertEqualsCanonicalizing($expected[1], $actual[1], $label . '/' . $key);
                    }
                    if (isset($waveCoverage[$locale])) {
                        $waveCoverage[$locale] += count($sameLocale);
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(13, $packages);
        self::assertGreaterThanOrEqual(440, $corpus);
        self::assertSame('ender/exception-bundle', $publicOwners['ender.error.generic']);
        self::assertSame('ender/http-kernel', $publicOwners['ender.http.not_found']);
        foreach ($waveCoverage as $locale => $values) {
            self::assertGreaterThanOrEqual(440, $values, $locale);
        }
    }

    public function testScriptsRemainDistinctAndAnUntranslatedVariantUsesTheConfiguredFallback(): void
    {
        $catalogues = new TextManager('en');
        GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog::populate($catalogues);
        self::assertSame('服务器内部错误', $catalogues->Translate('ender.http.internal_server_error', [], 'zh_Hans', 'http'));
        self::assertSame('伺服器內部錯誤', $catalogues->Translate('ender.http.internal_server_error', [], 'zh-hant', 'http'));
        self::assertFalse($catalogues->hasText('ender.error.generic', 'ar-DZ', 'exceptions'));
        self::assertSame('An unexpected error occurred.', $catalogues->Translate('ender.error.generic', [], 'ar-DZ', 'exceptions'));
        self::assertSame('حدث خطأ غير متوقع.', $catalogues->Translate('ender.error.generic', [], 'ar', 'exceptions'));
        self::assertSame('אירעה שגיאה בלתי צפויה.', $catalogues->Translate('ender.error.generic', [], 'he', 'exceptions'));
    }

    public function testExpandedLocalesLoadInThePackageAndRetainTheThreeLetterTag(): void
    {
        $catalogues = new TextManager('en');
        GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog::populate($catalogues);
        $key = 'ender.error.generic';
        $domain = 'exceptions';
        $english = $catalogues->getText($key, 'en', $domain);
        $directory = dirname(__DIR__, 2) . '/Php-Ender-ExceptionBundle/Translate';
        foreach (['ast', 'de', 'fa', 'pt-BR'] as $locale) {
            $values = json_decode(file_get_contents("$directory/Exception.$locale.json"), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($catalogues->hasText($key, $locale, $domain));
            self::assertSame($values[$key], $catalogues->Translate($key, [], $locale, $domain));
            self::assertNotSame($english, $values[$key]);
        }
        self::assertSame('ast', TextManager::normalizeLanguage('AST'));
        self::assertFalse($catalogues->hasText($key, 'arq', $domain));
        self::assertSame($english, $catalogues->Translate($key, [], 'arq', $domain));
    }

    public function testPersianUsesTheNewSelectorCatalogueInAnRtlFixture(): void
    {
        $selector = new LocaleSelector([
            ['code' => 'en', 'label' => 'English', 'direction' => 'ltr'],
            ['code' => 'fa', 'label' => 'فارسی', 'direction' => 'rtl'],
        ], static fn () => new SessionManager(new InMemorySessionStorage()), 'ender_test_locale', false);
        $odyssey = new Environment(new ArrayLoader(['test.odyssey' => '<main dir="rtl">{{ locale | language_selector }}</main>']));
        $page = $selector->Handle(new Request('GET', '/'), $odyssey,
            static fn () => new Response($odyssey->Render('test.odyssey', ['locale' => 'fa'])));
        $file = dirname(__DIR__, 2) . '/Php-Ender-WebAppBundle/Translate/LocaleName.fa.json';
        $values = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $title = $values['locale.selector.title'];
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $title);
        self::assertStringContainsString($title, $page->Content);
        self::assertStringContainsString('<bdi lang="fa" dir="rtl">فارسی</bdi>', $page->Content);
    }

    public function testDirectionAndNamesRenderInTheExistingSelector(): void
    {
        $selector = new LocaleSelector([
            ['code' => 'ar', 'label' => 'العربية', 'direction' => 'rtl'],
            ['code' => 'he', 'label' => 'עברית', 'direction' => 'rtl'],
            ['code' => 'zh-Hans', 'label' => '简体中文', 'direction' => 'ltr'],
            ['code' => 'zh-Hant', 'label' => '繁體中文', 'direction' => 'ltr'],
        ], static fn () => new SessionManager(new InMemorySessionStorage()), 'ender_test_locale', false);
        foreach ([
            'ar' => ['اختر لغة', 'rtl', 'العربية'], 'he' => ['בחירת שפה', 'rtl', 'עברית'],
            'zh-Hans' => ['选择语言', 'ltr', '简体中文'], 'zh-Hant' => ['選擇語言', 'ltr', '繁體中文'],
        ] as $locale => [$heading, $direction, $name]) {
            $odyssey = new Environment(new ArrayLoader(['test.odyssey' => '{{ locale | language_selector }}']));
            $page = $selector->Handle(new Request('GET', '/'), $odyssey,
                static fn () => new Response($odyssey->Render('test.odyssey', ['locale' => $locale])));
            self::assertStringContainsString($heading, $page->Content);
            self::assertStringContainsString('<bdi lang="' . $locale . '" dir="' . $direction . '">' . $name . '</bdi>', $page->Content);
        }
    }
}
