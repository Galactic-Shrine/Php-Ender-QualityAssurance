<?php
declare(strict_types=1);

use GalacticShrine\Ender\Config\ConfigRepository;
use GalacticShrine\Ender\OdysseyStorageBridge\VersionedPluginStateStore;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\StorageConfigBridge\VersionedConfigStore;
use GalacticShrine\Odyssey\Admin\Exception\StateConflictException;
use GalacticShrine\Odyssey\Admin\PluginAdministration;
use GalacticShrine\Odyssey\Plugin\PluginManager;
use GalacticShrine\Odyssey\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\withTmp;

final class StorageAdaptersTest extends TestCase
{
    public function testConfigurationUsesReadRevisionAndRejectsStaleEditor(): void
    {
        withTmp(static function (string $Directory): void {
            $Backend = new JsonStore($Directory);
            $A = new VersionedConfigStore($Backend, 'app.settings');
            $B = new VersionedConfigStore($Backend, 'app.settings');
            try { $A->write([]); self::fail('Read before write required.'); }
            catch (LogicException) { self::assertSame(0, $Backend->Load('app.settings')['revision']); }
            $ConfigA = new ConfigRepository();
            $ConfigB = new ConfigRepository();
            $ConfigA->load($A);
            $ConfigB->load($B);
            $ConfigA->set('app.locale', 'fr');
            $ConfigA->save($A);
            $ConfigB->set('app.locale', 'en');
            try { $ConfigB->save($B); self::fail('Expected conflict.'); }
            catch (StorageConflictException) { self::assertSame('fr', $Backend->Load('app.settings')['data']['app']['locale']); }
            $ConfigB->load($B);
            $ConfigB->set('app.locale', 'en');
            $ConfigB->save($B);
            self::assertSame(2, $Backend->Load('app.settings')['revision']);
        });
    }

    public function testOdysseyAdapterMapsConflictsAndPreservesRuntimeState(): void
    {
        withTmp(static function (string $Directory): void {
            $Backend = new JsonStore($Directory);
            $StoreA = new VersionedPluginStateStore($Backend);
            $StoreB = new VersionedPluginStateStore($Backend);
            $Plugins = new PluginManager();
            $Plugins->RegisterManifest(new PluginManifest('theme', '1.0.0'));
            $Admin = new PluginAdministration($Plugins, $StoreA);
            self::assertSame(['revision' => 0, 'plugins' => []], $Admin->Refresh());
            self::assertSame(1, $Admin->Apply('theme', 'enable', 0));
            try { $StoreB->Save(0, []); self::fail('Expected mapped conflict.'); }
            catch (StateConflictException $Error) { self::assertInstanceOf(StorageConflictException::class, $Error->getPrevious()); }
            try { $Admin->Apply('theme', 'disable', 0); self::fail('Expected stale admin rejection.'); }
            catch (StateConflictException) { self::assertTrue($Plugins->IsEnabled('theme')); }
            $Fresh = new PluginManager();
            $Fresh->RegisterManifest(new PluginManifest('theme', '1.0.0'));
            (new PluginAdministration($Fresh, $StoreB))->Refresh();
            self::assertTrue($Fresh->IsEnabled('theme'));
            self::assertSame(1, $StoreB->Load()['revision']);
        });
    }
}
