<?php

declare(strict_types=1);

use GalacticShrine\Ender\Security\Authorization\AccessDecision;
use GalacticShrine\Ender\Security\Authorization\AuthorizationChecker;
use GalacticShrine\Ender\Security\Authorization\RolePermissionProvider;
use GalacticShrine\Ender\Security\Authorization\VoterInterface;
use GalacticShrine\Ender\Security\Exception\AccessDeniedException;
use GalacticShrine\Ender\Security\Principal;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\ExceptionBundle\ExceptionMessageResolver;
use GalacticShrine\Ender\FrameworkBundle\FrameworkFactory;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;
use function GalacticShrine\Ender\Tests\Support\throws;

final class SecurityTest extends TestCase
{
    public function testDefaultDeniedAndDynamicRolePermissionChanges(): void
    {
        $Principal = new Principal(TestIds()->Generate(), ['ROLE_MEMBER']);
        $Roles = new RolePermissionProvider();
        $Auth = new AuthorizationChecker($Roles);
        self::assertFalse($Auth->IsGranted($Principal, 'forum.post'));
        $Roles->SetRole('ROLE_MEMBER', ['forum.post']);
        self::assertTrue($Auth->IsGranted($Principal, 'forum.post'));
        $Roles->SetRole('ROLE_MEMBER', []);
        self::assertFalse($Auth->IsGranted($Principal, 'forum.post'));
        throws(AccessDeniedException::class, static fn () => $Auth->Require($Principal, 'forum.post'));
    }

    public function testVoterDenyTakesPrecedenceOverRoleGrant(): void
    {
        $Principal = new Principal(TestIds()->Generate(), ['ROLE_ADMIN']);
        $Roles = new RolePermissionProvider();
        $Roles->SetRole('ROLE_ADMIN', ['thread.remove']);
        $Voter = new class implements VoterInterface {
            public function Vote(Principal $Principal, string $Permission, mixed $Subject = null): AccessDecision
            {
                return $Subject === 'locked' ? AccessDecision::Deny : AccessDecision::Abstain;
            }
        };
        $Auth = new AuthorizationChecker($Roles, [$Voter]);
        self::assertTrue($Auth->IsGranted($Principal, 'thread.remove', 'open'));
        self::assertFalse($Auth->IsGranted($Principal, 'thread.remove', 'locked'));
        self::assertFalse($Auth->IsGranted($Principal, 'unknown'));
    }

    public function testVoterMayExplicitlyGrantPermission(): void
    {
        $Principal = new Principal(TestIds()->Generate());
        $Auth = new AuthorizationChecker(new RolePermissionProvider(), [new class implements VoterInterface {
            public function Vote(Principal $Principal, string $Permission, mixed $Subject = null): AccessDecision
            {
                return $Permission === 'public.view' ? AccessDecision::Grant : AccessDecision::Abstain;
            }
        }]);
        self::assertTrue($Auth->IsGranted($Principal, 'public.view'));
        self::assertFalse($Auth->IsGranted($Principal, 'private.view'));
    }

    public function testAccessDeniedCanBeTranslatedAndContainsNoRoleDetails(): void
    {
        $Translations = new TextManager('en');
        $File = dirname(__DIR__) . '/src/GalacticShrine/Ender/Component/Security/resources/exceptions.fr.json';
        $Translations->loadFile($File);
        $Error = new AccessDeniedException();
        self::assertSame("Acc\u{00e8}s refus\u{00e9}.", (new ExceptionMessageResolver())->Resolve($Error, $Translations, 'fr'));
        self::assertSame('Access denied.', $Error->getMessage());
    }

    public function testStandardFrameworkRegistersFailClosedAuthorization(): void
    {
        $Runtime = FrameworkFactory::Create(sys_get_temp_dir(), false);
        try {
            $Auth = $Runtime->Services()->Get(AuthorizationChecker::class);
            self::assertFalse($Auth->IsGranted(new Principal(TestIds()->Generate()), 'secret.view'));
        } finally {
            $Runtime->Terminate();
        }
    }
}
