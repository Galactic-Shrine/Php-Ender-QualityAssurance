<?php

declare(strict_types=1);

use GalacticShrine\Ender\Application\{Configuration, WebKernel};
use GalacticShrine\Ender\Asset\AssetPublisher;
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\FrameworkBundle\Controller\AbstractController;
use GalacticShrine\Ender\HttpFoundation\{Cookie, Request, Response};
use GalacticShrine\Ender\OdysseyBridge\{ThemeContext, ThemeLoader};
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\WebAppBundle\{WebAppFactory, WebApplication};
use GalacticShrine\Odyssey\Exception\{SecurityException, TemplateException};
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class ThemeFixtureWebKernel extends WebKernel
{
    protected function ResolveThemeContext(Configuration $Configuration): ?ThemeContext
    {
        return new ThemeContext('Site', ['Foundation', 'Aurora'], 'Foundation', 'Aurora');
    }
}

final class ThemeFixtureController extends AbstractController
{
    public function Page(): Response
    {
        $Response = (new Response('old body', 422, [
            'x-site' => 'example', 'etag' => '"old"', 'content-length' => '8',
        ]))->WithCookie(new Cookie('theme_fixture', 'kept'));
        $Result = $this->Render('Views/Site/Home.odyssey', ['props' => ['title' => '<Card>']], $Response);
        if ($Response->Content !== 'old body' || $Response->Header('etag') !== '"old"') {
            throw new LogicException('The supplied response was modified.');
        }
        return $Result;
    }

    protected function Render(string $Template, array $Parameters = [], ?Response $Response = null): Response
    {
        return parent::Render($Template, $Parameters, $Response)->WithHeader('x-render-override', 'kept');
    }

    protected function RenderView(string $Template, array $Parameters = []): string
    {
        return '<article>' . parent::RenderView($Template, $Parameters) . '</article>';
    }
}

final class OdysseyThemeTest extends TestCase
{
    public function testTwoSitesKeepTheirThemeAcrossNestedRenderingAndAHotCache(): void
    {
        withTmp(function (string $Root): void {
            // Deliberately use a configured root outside the usual Templates directory.
            $Directory = $Root . '/CustomTemplates';
            $this->Compose($Directory);
            $Styles = 'main{background:url("../Images/Aurora/Mark.svg")}';
            $this->Write($Root, 'assets/CSS/Aurora.css', $Styles);
            $this->Write($Root, 'assets/Images/Aurora/Mark.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
            $Assets = new AssetPublisher($Root);
            self::assertSame(2, $Assets->Install());
            $Assets->Publish();
            $StyleUrl = '/CSS/Aurora.' . hash('sha256', $Styles) . '.css';
            $Site = new ThemeContext('Site', ['Foundation', 'Aurora'], 'Foundation', 'Aurora');
            $Roadmap = new ThemeContext('Roadmap', ['Copper'], 'Copper');
            $A = $this->Application($Root, $Directory, $Site);
            $B = $this->Application($Root, $Directory, $Roadmap);
            try {
                $First = $A->Handle(new Request('GET', '/'))->Content;
                self::assertSame('<main data-layout="aurora"><link rel="stylesheet" href="' . $StyleUrl . '">'
                    . '<h1>Aurora page</h1><p>Aurora include</p>'
                    . '<aside>Foundation &lt;Card&gt; <em>Aurora icon</em></aside><footer>Project library</footer></main>', $First);
                self::assertSame($Styles, file_get_contents($Root . '/public' . $StyleUrl));
                $Second = $B->Handle(new Request('GET', '/'))->Content;
                self::assertSame('<main data-layout="copper"><h1>Roadmap page</h1><p>Copper include</p>'
                    . '<aside>Project &lt;Card&gt; <em>Project icon</em></aside><footer>Project library</footer></main>', $Second);
                $Cache = glob($Root . '/cache/*.json');
                self::assertNotEmpty($Cache);
                self::assertSame($First, $A->Handle(new Request('GET', '/'))->Content);
                self::assertSame($Cache, glob($Root . '/cache/*.json'));

                $Fresh = $this->Application($Root, $Directory, $Site);
                try {
                    self::assertSame($First, $Fresh->Handle(new Request('GET', '/'))->Content);
                    self::assertSame($Cache, glob($Root . '/cache/*.json'));
                } finally {
                    $Fresh->Terminate();
                }
            } finally {
                $A->Terminate();
                $B->Terminate();
            }
        });
    }

    public function testWebKernelKeepsControllerOverridesAndExistingResponseMetadata(): void
    {
        withTmp(function (string $Root): void {
            $this->Compose($Root . '/Templates');
            $Saved = [$_SERVER, $_ENV];
            try {
                $_SERVER['APP_ENV'] = 'test';
                $_SERVER['ENDER_CONFIG_BACKEND'] = 'json';
                $_SERVER['ENDER_CONFIG_PATH'] = $Root . '/settings';
                $_SERVER['ENDER_CONFIG_KEY'] = 'theme-test';
                $_SERVER['ENDER_CONFIG_LAYOUT'] = 'documents';
                $_SERVER['ENDER_CONFIG_DATABASE_MODE'] = '';
                mkdir($Root . '/settings');
                (new JsonStore($Root . '/settings'))->Save('theme-test', 0, [
                    'schema' => 1,
                    'parameters' => ['framework' => ['locale' => 'en'], 'odyssey' => ['cache' => true]],
                    'services' => [ThemeFixtureController::class => ['class' => ThemeFixtureController::class]],
                    'routes' => ['home' => ['path' => '/', 'controller' => [ThemeFixtureController::class, 'Page']]],
                    'modules' => [], 'commands' => [], 'environments' => [],
                ]);
                foreach ([new WebKernel($Root), new ThemeFixtureWebKernel($Root)] as $Kernel) {
                    $Response = $Kernel->Handle(new Request('GET', '/'));
                    $Expected = $Kernel instanceof ThemeFixtureWebKernel ? 'aurora' : 'project';
                    self::assertSame(422, $Response->StatusCode);
                    self::assertSame('example', $Response->Header('x-site'));
                    self::assertSame('kept', $Response->Header('x-render-override'));
                    self::assertSame('text/html; charset=UTF-8', $Response->Header('content-type'));
                    self::assertNull($Response->Header('etag'));
                    self::assertNull($Response->Header('content-length'));
                    self::assertSame('theme_fixture', $Response->Cookies[0]->Name);
                    self::assertStringStartsWith('<article><main data-layout="' . $Expected . '">', $Response->Content);
                }
            } finally {
                [$_SERVER, $_ENV] = $Saved;
            }
        });
    }

    public function testInvalidOverridesAreDiagnosedInsteadOfFallingBack(): void
    {
        withTmp(function (string $Root): void {
            $this->Compose($Root);
            $this->Write($Root, 'Library/Broken.odyssey', 'Project fallback');
            $this->Write($Root, 'Themes/Aurora/Library/Broken.odyssey', '{% if true %}');
            $this->Write($Root, 'Library/Unreadable.odyssey', 'Project fallback');
            mkdir($Root . '/Themes/Aurora/Library/Unreadable.odyssey');
            $App = $this->Application($Root, $Root, new ThemeContext('Site', ['Aurora'], 'Aurora'));
            try {
                foreach (['Library/Broken', 'Library/Unreadable'] as $Name) {
                    try {
                        $App->Templates()->Render($Name);
                        self::fail('An invalid theme override must fail: ' . $Name);
                    } catch (TemplateException $Error) {
                        self::assertNotSame('', $Error->getMessage());
                    }
                }
            } finally {
                $App->Terminate();
            }
        });
    }

    public function testUnknownThemesAndUnsafeTemplatePathsAreRejected(): void
    {
        withTmp(function (string $Root): void {
            $this->Compose($Root);
            $Loader = new ThemeLoader($Root, new ThemeContext('Site', ['Aurora'], 'Aurora'));
            foreach (['Views/Roadmap/Home', '../Library/Shared', 'Themes/Copper/Layouts/Base.odyssey',
                'Project/Views/Roadmap/Home', 'Library/Shared.php'] as $Path) {
                try {
                    $Loader->GetSource($Path);
                    self::fail('An unsafe template path was accepted: ' . $Path);
                } catch (SecurityException $Error) {
                    self::assertNotSame('', $Error->getMessage());
                }
            }
            foreach (['Library/shared', 'Library/Unknown'] as $Path) {
                try {
                    $Loader->GetSource($Path);
                    self::fail('A wrong or unknown template path was accepted: ' . $Path);
                } catch (TemplateException $Error) {
                    self::assertStringContainsString('Library/', $Error->getMessage());
                }
            }
            try {
                new ThemeContext('Site', ['Aurora'], 'Aurora', 'Copper');
                self::fail('A theme from another site was accepted.');
            } catch (TemplateException $Error) {
                self::assertStringContainsString('not selectable', $Error->getMessage());
            }
            $this->expectException(TemplateException::class);
            $this->expectExceptionMessage('The configured theme directory does not exist');
            new ThemeLoader($Root, new ThemeContext('Site', ['Ghost'], 'Ghost'));
        });
    }

    private function Application(string $Root, string $Directory, ThemeContext $Context): WebApplication
    {
        $App = WebAppFactory::Create($Root, $Directory, LoadDotEnv: false, CacheDirectory: $Root . '/cache',
            ThemeContext: $Context);
        $App->Router()->Add(['GET'], '/', fn () => $App->View('Home', ['props' => ['title' => '<Card>']]));
        return $App;
    }

    private function Compose(string $Root): void
    {
        $Layout = '<main data-layout="{% block LayoutName %}project{% endblock %}">{% block Style %}{% endblock %}<h1>'
            . '{% block Heading %}{% endblock %}</h1>{% block Content %}{% endblock %}</main>';
        $Page = '{% extends "Layouts/Base.odyssey" %}{% block Heading %}PAGE_TITLE{% endblock %}{% block Content %}'
            . '{% include "Library/Lead.odyssey" %}{% component "Library/Card.odyssey" with props %}'
            . '{% include "Library/Shared.odyssey" %}{% endblock %}';
        foreach ([
            'Layouts/Base.odyssey' => $Layout,
            'Views/Site/Home.odyssey' => str_replace('PAGE_TITLE', 'Site page', $Page),
            'Views/Roadmap/Home.odyssey' => str_replace('PAGE_TITLE', 'Roadmap page', $Page),
            'Library/Lead.odyssey' => '<p>Project include</p>',
            'Library/Card.odyssey' => '<aside>Project {{ title }} {% include "Library/Icon.odyssey" %}</aside>',
            'Library/Icon.odyssey' => '<em>Project icon</em>',
            'Library/Shared.odyssey' => '<footer>Project library</footer>',
            'Themes/Foundation/Library/Card.odyssey' => '<aside>Foundation {{ title }} {% include "Library/Icon" %}</aside>',
            'Themes/Aurora/Views/Site/Home.odyssey' => '{% extends "Project/Views/Site/Home" %}{% block Heading %}Aurora page{% endblock %}',
            'Themes/Aurora/Layouts/Base.odyssey' => '{% extends "Project/Layouts/Base" %}{% block LayoutName %}aurora{% endblock %}'
                . '{% block Style %}<link rel="stylesheet" href="{{ "CSS/Aurora.css" | asset }}">{% endblock %}',
            'Themes/Aurora/Library/Lead.odyssey' => '<p>Aurora include</p>',
            'Themes/Aurora/Library/Icon.odyssey' => '<em>Aurora icon</em>',
            'Themes/Copper/Layouts/Base.odyssey' => '{% extends "Project/Layouts/Base" %}{% block LayoutName %}copper{% endblock %}',
            'Themes/Copper/Library/Lead.odyssey' => '<p>Copper include</p>',
        ] as $Name => $Source) {
            $this->Write($Root, $Name, $Source);
        }
    }

    private function Write(string $Root, string $Name, string $Source): void
    {
        $Path = $Root . '/' . $Name;
        if (!is_dir(dirname($Path))) {
            mkdir(dirname($Path), 0700, true);
        }
        file_put_contents($Path, $Source);
    }
}
