<?php

/**
 * Pony.fm - A community for pony fan music.
 * Copyright (C) 2026 Feld0.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace Tests;

use App\Http\Controllers\AuthController;
use App\Jobs\UpdateSearchIndexForEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use Mockery;

class PoniverseLinkTest extends TestCase
{
    use RefreshDatabase;

    private $file;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([UpdateSearchIndexForEntity::class]);
    }

    protected function tearDown(): void
    {
        if ($this->file) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    private function link(User $user, int $poniverseId)
    {
        DB::table('oauth2_tokens')->insert(User::poniverseLink($user->id, $poniverseId));
    }

    private function linkedId(User $user)
    {
        return DB::table('oauth2_tokens')->where('user_id', $user->id)->value('external_user_id');
    }

    private function logIn(int $poniverseId, string $username)
    {
        $provider = Mockery::mock(GenericProvider::class);
        $provider->shouldReceive('setPkceCode');
        $provider->shouldReceive('getAccessToken')->andReturn(new AccessToken(['access_token' => 'token']));
        $provider->shouldReceive('getResourceOwner')->andReturn(new GenericResourceOwner([
            'sub' => (string) $poniverseId,
            'preferred_username' => $username,
            'name' => $username,
            'email' => 'somepony@example.com',
        ], 'sub'));

        $this->app->bind(AuthController::class, fn () => new class($provider) extends AuthController
        {
            public function __construct(private GenericProvider $provider)
            {
            }

            protected function oauthProvider(): GenericProvider
            {
                return $this->provider;
            }
        });

        Auth::logout();
        $this->withSession(['oauth2_state' => 'state', 'oauth2_pkce_code' => 'pkce'])
            ->call('GET', '/auth/oauth', ['code' => 'code', 'state' => 'state']);
        $this->assertResponseStatus(302);

        return Auth::user();
    }

    private function runCommand(string $accounts, array $options = []): int
    {
        $this->file = $this->file ?: tempnam(sys_get_temp_dir(), 'poniverse');
        file_put_contents($this->file, $accounts);

        return $this->app[\Illuminate\Contracts\Console\Kernel::class]
            ->call('accounts:link-poniverse', ['file' => $this->file] + $options);
    }

    public function testAnUnlinkedUserIsNotMatchedByUsername()
    {
        $user = User::factory()->create(['username' => 'Rarity']);

        $other = $this->logIn(7, 'rarity');

        $this->assertNotSame($user->id, $other->id);
        $this->assertNull($this->linkedId($user));
        $this->assertEquals(7, $this->linkedId($other));
    }

    public function testALinkedUserIsFoundAfterTheirUsernameChanges()
    {
        $user = User::factory()->create(['username' => 'rarity']);
        $this->link($user, 7);

        $this->assertSame($user->id, $this->logIn(7, 'sweetiebelle')->id);
        $this->assertSame(1, DB::table('oauth2_tokens')->count());
    }

    public function testALinkedUserIsNotMatchedByUsername()
    {
        $user = User::factory()->create(['username' => 'rarity']);
        $this->link($user, 7);

        $other = $this->logIn(8, 'rarity');

        $this->assertNotSame($user->id, $other->id);
        $this->assertEquals(8, $this->linkedId($other));
        $this->assertEquals(7, $this->linkedId($user));
    }

    public function testANewUserIsCreatedAndLinked()
    {
        $user = $this->logIn(7, 'rarity');

        $this->assertSame('rarity', $user->username);
        $this->assertEquals(7, $this->linkedId($user));
        $this->assertGreaterThan(0, $user->emailSubscriptions()->count());
    }

    public function testTheCommandOnlySavesWhenAsked()
    {
        $user = User::factory()->create(['username' => 'Rarity']);

        $this->assertSame(0, $this->runCommand("7\trarity\n"));
        $this->assertNull($this->linkedId($user));

        $this->assertSame(0, $this->runCommand("7\trarity\n", ['--save' => true]));
        $this->assertEquals(7, $this->linkedId($user));

        // Running it again changes nothing.
        $this->assertSame(0, $this->runCommand("7\trarity\n", ['--save' => true]));
        $this->assertSame(1, DB::table('oauth2_tokens')->count());
    }

    public function testTheCommandSkipsUsersItCannotBeSureAbout()
    {
        $linked = User::factory()->create(['username' => 'rarity']);
        $this->link($linked, 7);
        User::factory()->create(['username' => 'RARITY']);
        User::factory()->create(['username' => 'applejack']);
        User::factory()->create(['username' => 'AppleJack']);
        User::factory()->create(['username' => 'unknown']);
        User::factory()->create(['username' => null]);
        User::factory()->create(['username' => 'archived', 'is_archived' => true]);
        $numeric = User::factory()->create(['username' => '12345']);

        $this->runCommand("7\trarity\n8\tapplejack\n9\tarchived\n10\t12345\n", ['--save' => true]);

        $this->assertSame(2, DB::table('oauth2_tokens')->count());
        $this->assertEquals(10, $this->linkedId($numeric));
    }

    public function testTheCommandRefusesAFileItCannotRead()
    {
        User::factory()->create(['username' => 'rarity']);

        foreach (['', "id\tusername\n7\trarity\n", "7,rarity\n"] as $accounts) {
            $this->assertSame(1, $this->runCommand($accounts, ['--save' => true]));
        }

        $this->assertSame(0, DB::table('oauth2_tokens')->count());
    }
}
