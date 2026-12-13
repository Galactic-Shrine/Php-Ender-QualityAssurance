<?php
declare(strict_types=1);

use GalacticShrine\Ender\HttpFoundation\{Request, Response};
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use GalacticShrine\Ender\WebAppBundle\LocaleSelector;
use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Odyssey\Loader\ArrayLoader;
use PHPUnit\Framework\TestCase;

final class LocaleSelectorTest extends TestCase
{
    public function testTheSelectorRendersTranslatedAndNativeNamesForEnabledLocales(): void
    {
        $Selector = new LocaleSelector([
            ['code' => 'en', 'label' => 'English', 'direction' => 'ltr'],
            ['code' => 'fr', 'label' => 'Français', 'direction' => 'ltr'],
            ['code' => 'ja', 'label' => '日本語', 'direction' => 'ltr'],
            ['code' => 'ar', 'label' => 'العربية', 'direction' => 'rtl'],
        ], static fn () => new SessionManager(new InMemorySessionStorage()), 'ender_test_locale', false);

        foreach ([
            'fr' => ['Anglais (<bdi lang="en" dir="ltr">English</bdi>)', 'Japonais (<bdi lang="ja" dir="ltr">日本語</bdi>)'],
            'en' => ['French (<bdi lang="fr" dir="ltr">Français</bdi>)', 'Japanese (<bdi lang="ja" dir="ltr">日本語</bdi>)'],
        ] as $Locale => $Labels) {
            $Odyssey = new Environment(new ArrayLoader(['test.odyssey' => '{{ locale | language_selector }}']));
            $Page = $Selector->Handle(new Request('GET', '/'), $Odyssey,
                static fn () => new Response($Odyssey->Render('test.odyssey', ['locale' => $Locale])));

            foreach ($Labels as $Label) {
                self::assertStringContainsString($Label, $Page->Content);
            }
            self::assertStringContainsString('<bdi lang="ar" dir="rtl">العربية</bdi>', $Page->Content);
            self::assertStringNotContainsString('name="locale" value="es"', $Page->Content);
        }
    }

    public function testThePreferenceIsReadBeforeTheWebHandlerAndNeverForJsonRequests(): void
    {
        $Storage = new InMemorySessionStorage();
        $Opened = 0;
        $Selector = new LocaleSelector([
            ['code' => 'en', 'label' => 'English', 'direction' => 'ltr'],
            ['code' => 'fr', 'label' => 'Français', 'direction' => 'ltr'],
        ], static function () use ($Storage, &$Opened): SessionManager {
            ++$Opened;
            return new SessionManager($Storage);
        }, 'ender_test_locale', false);
        $Templates = static fn () => new Environment(new ArrayLoader([]));
        $Render = static fn (Request $Request) => new Response(
            $Request->Attribute(LocaleSelector::ATTRIBUTE, 'fr'), Headers: ['content-type' => 'text/html']);

        $Default = $Selector->Handle(new Request('GET', '/'), $Templates(), $Render);
        self::assertSame('fr', $Default->Content);
        self::assertSame([], $Default->Cookies);
        self::assertSame(0, $Opened);
        $Post = ['host' => 'localhost', 'origin' => 'http://localhost', 'content-type' => 'application/x-www-form-urlencoded'];
        $BadOrigin = new Request('POST', '/_locale', ['sec-fetch-site' => 'cross-site'] + $Post, 'locale=en');
        self::assertSame(403, $Selector->Handle($BadOrigin, $Templates(), $Render)->StatusCode);
        $BadPath = new Request('POST', '/_locale', $Post, 'locale=en&return_to=%2F%2Fexample.invalid');
        self::assertSame(400, $Selector->Handle($BadPath, $Templates(), $Render)->StatusCode);
        self::assertSame(0, $Opened);

        $Choice = $Selector->Handle(new Request('POST', '/_locale', $Post, 'locale=en&return_to=%2Fprofil'), $Templates(), $Render);
        self::assertSame(303, $Choice->StatusCode);
        self::assertSame('/profil', $Choice->Header('location'));
        self::assertSame(1, $Opened);
        $Cookie = 'ender_test_locale=' . $Choice->Cookies[0]->Value;
        $Page = $Selector->Handle(new Request('GET', '/profil', ['cookie' => $Cookie]), $Templates(), $Render);
        self::assertSame('en', $Page->Content);
        self::assertSame('private, no-store', $Page->Header('cache-control'));
        self::assertSame(2, $Opened);

        $Api = $Selector->Handle(new Request('GET', '/api', ['cookie' => $Cookie, 'accept' => 'application/json']), $Templates(),
            static fn (Request $Request) => new Response($Request->Attribute(LocaleSelector::ATTRIBUTE, 'stateless'), Headers: ['content-type' => 'application/json']));
        self::assertSame('stateless', $Api->Content);
        self::assertSame([], $Api->Cookies);
        self::assertSame(2, $Opened);
    }
}
