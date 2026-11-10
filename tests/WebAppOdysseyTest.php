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
        $App = WebAppFactory::Create($Root, $Root . '/examples/webapp/templates', LoadDotenv: false);
        try {
            $Container = $App->Runtime()->Services();
            self::assertInstanceOf(Environment::class, $Container->Get(Environment::class));
            self::assertInstanceOf(TemplateEngineInterface::class, $Container->Get(TemplateEngineInterface::class));
            self::assertInstanceOf(TemplateRenderer::class, $Container->Get(TemplateRenderer::class));
            $App->Router()->Add(['GET'], '/', fn () => $App->View('home.odyssey', ['title' => '<Web>']));
            $Response = $App->Handle(new Request('GET', '/'));
            self::assertSame(200, $Response->StatusCode);
            self::assertSame('text/html; charset=UTF-8', $Response->Header('content-type'));
            self::assertStringContainsString('&lt;Web&gt;', $Response->Content);
            self::assertSame('nosniff', $Response->Header('x-content-type-options'));
        } finally { $App->Terminate(); }
    }

    public function testWebApplicationRegistersTranslationFilterAndEscapesTranslations(): void
    {
        $Root = dirname(__DIR__);
        $App = WebAppFactory::Create($Root, $Root . '/examples/webapp/templates', LoadDotenv: false, Locale: 'fr');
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
        $Runtime = FrameworkFactory::Create($Root, LoadDotenv: false);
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
}
