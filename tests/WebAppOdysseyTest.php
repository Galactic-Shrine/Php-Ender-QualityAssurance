<?php
declare(strict_types=1);

use GalacticShrine\Ender\WebAppBundle\WebAppFactory;
use GalacticShrine\Ender\Asset\AssetPublisher;
use GalacticShrine\Ender\FrameworkBundle\FrameworkFactory;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\Template\TemplateEngineInterface;
use GalacticShrine\Ender\Template\TemplateRenderer;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Odyssey\Environment\Environment;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class WebAppOdysseyTest extends TestCase
{
    public function testWebApplicationAutomaticallySelectsOdyssey(): void
    {
        $Root = dirname(__DIR__);
        $App = WebAppFactory::Create($Root, $Root . '/../『Aide』 Demo/Php-Ender-DemoWeb/templates', LoadDotEnv: false);
        try {
            $Container = $App->Runtime()->Services();
            self::assertInstanceOf(Environment::class, $Container->Get(Environment::class));
            self::assertInstanceOf(TemplateEngineInterface::class, $Container->Get(TemplateEngineInterface::class));
            self::assertInstanceOf(TemplateRenderer::class, $Container->Get(TemplateRenderer::class));
            $App->Router()->Add(['GET'], '/', fn () => $App->View('home/index.odyssey', ['locale' => 'en', 'features' => []]));
            $Response = $App->Handle(new Request('GET', '/'));
            self::assertSame(200, $Response->StatusCode);
            self::assertSame('text/html; charset=UTF-8', $Response->Header('content-type'));
            self::assertStringContainsString('Odyssey TE', $Response->Content);
            self::assertMatchesRegularExpression('~href="/CSS/ender(?:\.[a-f0-9]{64})?\.css"~', $Response->Content);
            self::assertSame('&lt;Web&gt;', $Container->Get(Environment::class)->RenderString('{{ title }}', ['title' => '<Web>']));
            self::assertSame('nosniff', $Response->Header('x-content-type-options'));
        } finally { $App->Terminate(); }
    }

    public function testWebApplicationRegistersTranslationFilterAndEscapesTranslations(): void
    {
        $Root = dirname(__DIR__);
        $App = WebAppFactory::Create($Root, $Root . '/../『Aide』 Demo/Php-Ender-DemoWeb/templates', LoadDotEnv: false, Locale: 'fr');
        try {
            $Text = $App->Runtime()->Services()->Get(TextManager::class);
            $Text->addText('fr', 'page.welcome', '<Bienvenue>', 'messages');
            $Html = $App->Runtime()->Services()->Get(Environment::class)
                ->RenderString('{{ "page.welcome" | trans }}');
            self::assertSame('&lt;Bienvenue&gt;', $Html);
        } finally { $App->Terminate(); }
    }

    public function testTheWebDemoResolvesItsVersionedStylesheetAfterPublication(): void
    {
        withTmp(function (string $Root): void {
            $Demo = dirname(__DIR__, 2) . '/『Aide』 Demo/Php-Ender-DemoWeb';
            mkdir($Root . '/config/packages', 0700, true);
            mkdir($Root . '/assets/styles', 0700, true);
            copy($Demo . '/config/packages/assets.json', $Root . '/config/packages/assets.json');
            copy($Demo . '/assets/styles/ender.css', $Root . '/assets/styles/ender.css');
            $Publisher = new AssetPublisher($Root);
            self::assertSame(1, $Publisher->Install());
            $Publisher->Publish();

            $App = WebAppFactory::Create($Root, $Demo . '/templates', LoadDotEnv: false);
            try {
                $App->Router()->Add(['GET'], '/', fn () => $App->View('home/index.odyssey', ['locale' => 'en', 'features' => []]));
                $Response = $App->Handle(new Request('GET', '/'));
                $Checksum = hash_file('sha256', $Demo . '/assets/styles/ender.css');
                $Url = '/CSS/ender.' . $Checksum . '.css';
                self::assertSame(200, $Response->StatusCode);
                self::assertStringContainsString('href="' . $Url . '"', $Response->Content);
                self::assertSame($Checksum, hash_file('sha256', $Root . '/public' . $Url));
            } finally {
                $App->Terminate();
            }
        });
    }

    public function testNonWebFrameworkIsNotForcedToLoadAnyTemplateEngine(): void
    {
        $Root = dirname(__DIR__);
        $Runtime = FrameworkFactory::Create($Root, LoadDotEnv: false);
        try {
            self::assertFalse($Runtime->Services()->Has(TemplateEngineInterface::class));
        } finally { $Runtime->Terminate(); }
    }

    public function testTemplateContractAcceptsOtherFutureEngines(): void
    {
        $Engine = new class implements TemplateEngineInterface {
            public function Render(string $Template, array $Variables = []): string {
                return $Template . ':' . ($Variables['name'] ?? '');
            }
        };
        self::assertSame('page:Ender', (new TemplateRenderer($Engine))->Render('page', ['name' => 'Ender']));
    }

    public function testAssetsRejectTraversalAndExternalUrls(): void
    {
        $Assets = new \GalacticShrine\Ender\Asset\AssetManager('/assets', 'v1');
        self::assertSame('/assets/css/ender.css?v=v1', $Assets->Url('css/ender.css'));
        foreach (['../.env', 'https://other.test/a.css', '/admin.css', 'css//a.css', 'css/%2e%2e/x'] as $Invalid) {
            try { $Assets->Url($Invalid); self::fail('Invalid URL was accepted: ' . $Invalid); }
            catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
    }

    public function testTranslationFilterAcceptsParameterArraysAndEscapesOutput(): void
    {
        $Root = dirname(__DIR__);
        $App = WebAppFactory::Create($Root, $Root . '/../『Aide』 Demo/Php-Ender-DemoWeb/templates', LoadDotEnv: false, Locale: 'fr');
        try {
            $Text = $App->Runtime()->Services()->Get(TextManager::class);
            $Text->addText('fr', 'welcome.named', 'Bonjour {name}');
            self::assertSame('Bonjour &lt;Ada&gt;', $App->Runtime()->Services()->Get(Environment::class)
                ->RenderString('{{ "welcome.named" | trans("messages", params) }}', ['params' => ['name' => '<Ada>']]));
        } finally { $App->Terminate(); }
    }
}
