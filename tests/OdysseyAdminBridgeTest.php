<?php

declare(strict_types=1);

use GalacticShrine\Ender\Csrf\CsrfTokenManager;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\OdysseyAdminBridge\OdysseyAdminRoutes;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Security\Authorization\AuthorizationChecker;
use GalacticShrine\Ender\Security\Authorization\RolePermissionProvider;
use GalacticShrine\Ender\Security\Principal;
use GalacticShrine\Ender\Session\Session;
use GalacticShrine\Odyssey\Admin\PluginAdministration;
use GalacticShrine\Odyssey\Admin\Storage\JsonPluginStateStore;
use GalacticShrine\Odyssey\Admin\Storage\SqlitePluginStateStore;
use GalacticShrine\Odyssey\Plugin\PluginManager;
use GalacticShrine\Odyssey\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;

final class OdysseyAdminBridgeTest extends TestCase
{
    public function testSqliteAdministrationExposesUpdatesOnlyAfterAuthorizationAndRejectsStaleEdits(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('ext-pdo_sqlite is not installed'); }
        $Router = new Router();
        $Kernel = new HttpKernel($Router);
        $Roles = new RolePermissionProvider();
        $Roles->SetRole('maintainer', ['odyssey.plugins.manage']);
        $Manager = new PluginManager();
        $Manager->RegisterManifest(new PluginManifest('theme', '1.0.0'));
        $Store = new SqlitePluginStateStore(new PDO('sqlite::memory:'));
        (new OdysseyAdminRoutes($Router, new PluginAdministration($Manager, $Store), $Manager,
            new AuthorizationChecker($Roles), new CsrfTokenManager(), Releases: [
                new PluginManifest('theme', '1.1.0'),
                new PluginManifest('theme', '2.0.0', PhpConstraint: '>=99.0'),
            ]))->Register();
        $Admin = new Principal(TestIds()->Generate(), ['maintainer']);
        $Session = new Session(str_repeat('c', 64));
        $Get = static fn (): Request => (new Request('GET', '/_odyssey'))
            ->WithAttribute(Principal::class, $Admin)->WithAttribute(Session::class, $Session);
        $Post = static fn (array $Data): Request => (new Request('POST', '/_odyssey/plugins',
            ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($Data)))
            ->WithAttribute(Principal::class, $Admin)->WithAttribute(Session::class, $Session);
        $Denied = $Kernel->Handle(new Request('GET', '/_odyssey'));
        self::assertSame(401, $Denied->StatusCode);
        self::assertStringNotContainsString('1.1.0', $Denied->Content);
        $Page = $Kernel->Handle($Get());
        self::assertSame(200, $Page->StatusCode);
        self::assertSame('no-store', $Page->Header('cache-control'));
        self::assertStringContainsString('1.1.0', $Page->Content);
        self::assertStringContainsString('PHP or Odyssey version is incompatible', $Page->Content);
        self::assertSame(0, $Store->Load()['revision']);
        self::assertFalse($Manager->IsEnabled('theme'));
        preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
        // Another administrator saves after this page was rendered.
        self::assertSame(1, $Store->Save(0, $Manager->ExportStates()));
        self::assertSame(409, $Kernel->Handle($Post([
            'plugin' => 'theme', 'operation' => 'enable', 'revision' => '0', '_csrf_token' => $Token[1],
        ]))->StatusCode);
        self::assertFalse($Manager->IsEnabled('theme'));
        $Page = $Kernel->Handle($Get());
        preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
        self::assertSame(303, $Kernel->Handle($Post([
            'plugin' => 'theme', 'operation' => 'enable', 'revision' => '1', '_csrf_token' => $Token[1],
        ]))->StatusCode);
        self::assertTrue($Manager->IsEnabled('theme'));
        self::assertSame(2, $Store->Load()['revision']);
        $Page = $Kernel->Handle($Get());
        preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
        self::assertSame(422, $Kernel->Handle($Post([
            'plugin' => 'theme', 'operation' => 'update', 'revision' => '2', '_csrf_token' => $Token[1],
        ]))->StatusCode);
        self::assertSame(2, $Store->Load()['revision']);
        self::assertSame('1.0.0', $Manager->Manifest('theme')->Version);
    }

    public function testAdminEndpointsRequireExplicitRegistrationAndPermissionAndCsrf(): void
    {
        $Directory = sys_get_temp_dir() . '/ender-odyssey-' . bin2hex(random_bytes(6));
        mkdir($Directory, 0700);
        try {
            $Router = new Router();
            $Kernel = new HttpKernel($Router);
            self::assertSame(404, $Kernel->Handle(new Request('GET', '/_odyssey'))->StatusCode);
            $Roles = new RolePermissionProvider();
            $Roles->SetRole('admin', ['odyssey.plugins.manage']);
            $Roles->SetRole('visitor', []);
            $Manager = new PluginManager();
            $Manager->RegisterManifest(new PluginManifest('seo', '1.0.0', SettingsSchema: [
                'description' => ['type' => 'string', 'default' => 'Default'],
            ]));
            $Store = new JsonPluginStateStore($Directory . '/state.json');
            (new OdysseyAdminRoutes($Router, new PluginAdministration($Manager, $Store), $Manager,
                new AuthorizationChecker($Roles), new CsrfTokenManager()))->Register();
            $Session = new Session(str_repeat('a', 64));
            $Admin = new Principal(TestIds()->Generate(), ['admin']);
            $Visitor = new Principal(TestIds()->Generate(), ['visitor']);
            self::assertSame(401, $Kernel->Handle(new Request('GET', '/_odyssey'))->StatusCode);
            self::assertSame(403, $Kernel->Handle((new Request('GET', '/_odyssey'))
                ->WithAttribute(Principal::class, $Visitor)->WithAttribute(Session::class, $Session))->StatusCode);
            self::assertSame(403, $Kernel->Handle((new Request('GET', '/_odyssey'))
                ->WithAttribute(Principal::class, $Admin))->StatusCode);
            $Page = $Kernel->Handle((new Request('GET', '/_odyssey'))
                ->WithAttribute(Principal::class, $Admin)->WithAttribute(Session::class, $Session));
            self::assertSame(200, $Page->StatusCode);
            self::assertSame('no-store', $Page->Header('cache-control'));
            self::assertStringContainsString('<form', $Page->Content);
            preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Match);
            self::assertNotEmpty($Match[1] ?? null);
            $Request = static function (string $Body) use ($Admin, $Session): Request {
                return (new Request('POST', '/_odyssey/plugins', ['content-type' => 'application/x-www-form-urlencoded'], $Body))
                    ->WithAttribute(Principal::class, $Admin)->WithAttribute(Session::class, $Session);
            };
            $Body = http_build_query(['plugin' => 'seo', 'operation' => 'enable', 'revision' => '0']);
            self::assertSame(403, $Kernel->Handle($Request($Body))->StatusCode);
            self::assertFalse($Manager->IsEnabled('seo'));
            $Body .= '&_csrf_token=' . $Match[1];
            self::assertSame(303, $Kernel->Handle($Request($Body))->StatusCode);
            self::assertTrue($Manager->IsEnabled('seo'));
            self::assertSame(1, $Store->Load()['revision']);
            self::assertSame(403, $Kernel->Handle($Request($Body))->StatusCode);
            self::assertTrue($Manager->IsEnabled('seo'));
            $Page = $Kernel->Handle((new Request('GET', '/_odyssey'))
                ->WithAttribute(Principal::class, $Admin)->WithAttribute(Session::class, $Session));
            preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Next);
            self::assertSame(409, $Kernel->Handle($Request(http_build_query([
                'plugin' => 'seo', 'operation' => 'disable', 'revision' => '0', '_csrf_token' => $Next[1],
            ])))->StatusCode);
            self::assertTrue($Manager->IsEnabled('seo'));
        } finally {
            foreach (glob($Directory . '/*') ?: [] as $File) { unlink($File); }
            rmdir($Directory);
        }
    }
    public function testConfigurationFormConvertsTypedValuesAndRejectsUnknownFields(): void
    {
        $Directory = sys_get_temp_dir() . '/ender-odyssey-' . bin2hex(random_bytes(6));
        mkdir($Directory, 0700);
        try {
            $Router = new Router();
            $Kernel = new HttpKernel($Router);
            $Permissions = new RolePermissionProvider();
            $Permissions->SetRole('maintainer', ['odyssey.plugins.manage']);
            $Manager = new PluginManager();
            $Manager->RegisterManifest(new PluginManifest('theme', '1.0.0', SettingsSchema: [
                'title' => ['type' => 'string', 'default' => 'Hello'],
                'show' => ['type' => 'boolean', 'default' => false],
                'count' => ['type' => 'integer', 'default' => 2],
            ]));
            $Store = new JsonPluginStateStore($Directory . '/state.json');
            (new OdysseyAdminRoutes($Router, new PluginAdministration($Manager, $Store), $Manager,
                new AuthorizationChecker($Permissions), new CsrfTokenManager()))->Register();
            $Session = new Session(str_repeat('b', 64));
            $Principal = new Principal(TestIds()->Generate(), ['maintainer']);
            $Get = static fn (): Request => (new Request('GET', '/_odyssey'))
                ->WithAttribute(Session::class, $Session)->WithAttribute(Principal::class, $Principal);
            $Post = static fn (array $Values): Request => (new Request('POST', '/_odyssey/plugins',
                ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($Values)))
                ->WithAttribute(Session::class, $Session)->WithAttribute(Principal::class, $Principal);
            $Page = $Kernel->Handle($Get());
            preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
            self::assertSame(303, $Kernel->Handle($Post([
                'plugin' => 'theme', 'operation' => 'configure', 'revision' => '0',
                '_csrf_token' => $Token[1], 'settings' => ['title' => '<b>', 'show' => 'true', 'count' => '7'],
            ]))->StatusCode);
            self::assertSame(['title' => '<b>', 'show' => true, 'count' => 7], $Manager->Settings('theme'));
            self::assertSame(1, $Store->Load()['revision']);
            $Page = $Kernel->Handle($Get());
            preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
            self::assertSame(422, $Kernel->Handle($Post([
                'plugin' => 'theme', 'operation' => 'configure', 'revision' => '1',
                '_csrf_token' => $Token[1], 'settings' => ['show' => 'not_boolean'],
            ]))->StatusCode);
            self::assertSame(1, $Store->Load()['revision']);
            self::assertSame(true, $Manager->Settings('theme')['show']);
            $Page = $Kernel->Handle($Get());
            preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $Page->Content, $Token);
            self::assertSame(422, $Kernel->Handle($Post([
                'plugin' => 'theme', 'operation' => 'install', 'revision' => '1', '_csrf_token' => $Token[1],
            ]))->StatusCode);
            self::assertSame(1, $Store->Load()['revision']);
        } finally {
            foreach (glob($Directory . '/*') ?: [] as $File) { unlink($File); }
            rmdir($Directory);
        }
    }
}
