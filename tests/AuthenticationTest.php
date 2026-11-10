<?php

declare(strict_types=1);

use GalacticShrine\Ender\Authentication\Password\PasswordAuthenticator;
use GalacticShrine\Ender\Authentication\Password\PasswordHasher;
use GalacticShrine\Ender\Authentication\Session\SessionAuthenticator;
use GalacticShrine\Ender\Authentication\Token\BearerTokenAuthenticator;
use GalacticShrine\Ender\Authentication\Token\InMemoryTokenProvider;
use GalacticShrine\Ender\Authentication\User\InMemoryUserProvider;
use GalacticShrine\Ender\Authentication\User\UserAccount;
use GalacticShrine\Ender\Session\SessionManager;
use GalacticShrine\Ender\Session\Storage\InMemorySessionStorage;
use PHPUnit\Framework\TestCase;
use function GalacticShrine\Ender\Tests\Support\TestIds;

final class AuthenticationTest extends TestCase
{
    public function testPasswordHashingVerificationAndRehashPolicy(): void
    {
        $Hasher = new PasswordHasher();
        $Hash = $Hasher->Hash('A reasonably strong test password with symbols !');
        self::assertTrue($Hasher->Verify('A reasonably strong test password with symbols !', $Hash));
        self::assertFalse($Hasher->Verify('wrong', $Hash));
        self::assertFalse($Hasher->NeedsRehash($Hash));
    }

    public function testUnknownDisabledAndInvalidPasswordsFailWithoutAccountDisclosure(): void
    {
        $Hasher = new PasswordHasher();
        $Users = new InMemoryUserProvider();
        $Id = TestIds()->Generate();
        $Users->Set(new UserAccount($Id, 'alice', $Hasher->Hash('correct password'), ['ROLE_USER']));
        $Auth = new PasswordAuthenticator($Users, $Hasher);
        self::assertNull($Auth->Authenticate('not-present', 'incorrect password'));
        self::assertNull($Auth->Authenticate('alice', 'incorrect password'));
        self::assertSame(['ROLE_USER'], $Auth->Authenticate('alice', 'correct password')?->Roles());
        $Users->Set(new UserAccount($Id, 'alice', $Hasher->Hash('correct password'), ['ROLE_USER'], false));
        self::assertNull($Auth->Authenticate('alice', 'correct password'));
    }

    public function testLoginRotatesIdAndRolesAreDynamicallyReloaded(): void
    {
        $Id = TestIds()->Generate();
        $Users = new InMemoryUserProvider();
        $Users->Set(new UserAccount($Id, 'alice', 'hash', ['ROLE_MEMBER']));
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Session = $Sessions->Start();
        $OldId = $Session->Id();
        $Auth = new SessionAuthenticator($Users, $Sessions);
        $Auth->Login($Session, $Users->FindByUsername('alice')->ToPrincipal());
        self::assertFalse($OldId === $Session->Id());
        $Sessions->Save($Session);
        $Second = $Sessions->Start($Session->Id());
        self::assertSame(['ROLE_MEMBER'], $Auth->Current($Second)?->Roles());
        $Users->Set(new UserAccount($Id, 'alice', 'hash', ['ROLE_ADMIN']));
        self::assertSame(['ROLE_ADMIN'], $Auth->Current($Second)?->Roles());
        $Users->Set(new UserAccount($Id, 'alice', 'hash', ['ROLE_ADMIN'], false));
        self::assertNull($Auth->Current($Second));
    }

    public function testLogoutInvalidatesExistingSession(): void
    {
        $Users = new InMemoryUserProvider();
        $Account = new UserAccount(TestIds()->Generate(), 'alice', 'hash', []);
        $Users->Set($Account);
        $Sessions = new SessionManager(new InMemorySessionStorage());
        $Auth = new SessionAuthenticator($Users, $Sessions);
        $Session = $Sessions->Start();
        $Auth->Login($Session, $Account->ToPrincipal());
        $Sessions->Save($Session);
        $PreviousId = $Session->Id();
        $Auth->Logout($Session);
        self::assertFalse($PreviousId === $Session->Id());
        self::assertNull($Auth->Current($Session));
        self::assertTrue($Sessions->Start($PreviousId)->IsNew());
    }

    public function testFrameworkBundleRegistersStandardSecurityPrimitives(): void
    {
        $Runtime = \GalacticShrine\Ender\FrameworkBundle\FrameworkFactory::Create(sys_get_temp_dir(), false);
        try {
            self::assertTrue($Runtime->Services()->Get(SessionManager::class) instanceof SessionManager);
            self::assertTrue($Runtime->Services()->Get(\GalacticShrine\Ender\Csrf\CsrfTokenManager::class)
                instanceof \GalacticShrine\Ender\Csrf\CsrfTokenManager);
            self::assertTrue($Runtime->Services()->Get(PasswordHasher::class) instanceof PasswordHasher);
        } finally { $Runtime->Terminate(); }
    }

    public function testBearerTokenProviderHashesAndRevokesTokens(): void
    {
        $Tokens = new InMemoryTokenProvider();
        $Principal = (new UserAccount(TestIds()->Generate(), 'alice', 'hash'))->ToPrincipal();
        $Token = bin2hex(random_bytes(32));
        $Tokens->Add($Token, $Principal);
        $Auth = new BearerTokenAuthenticator($Tokens);
        self::assertSame($Principal, $Auth->Authenticate($Token));
        self::assertNull($Auth->Authenticate('bad'));
        $Tokens->Revoke($Token);
        self::assertNull($Auth->Authenticate($Token));
    }
}
