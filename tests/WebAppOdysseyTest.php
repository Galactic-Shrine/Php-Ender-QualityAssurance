<?php
declare(strict_types=1);

use GalacticShrine\Ender\WebAppBundle\WebAppFactory;
use GalacticShrine\Ender\FrameworkBundle\FrameworkFactory;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\Template\TemplateEngineInterface;
use GalacticShrine\Ender\Template\TemplateRenderer;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Odyssey\Environment\Environment;
use PHPUnit\Framework\TestCase;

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
            self::assertStringContainsString('href="/assets/styles/ender.css"', $Response->Content);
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
