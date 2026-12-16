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

use App\Http\Middleware\VerifyCsrfToken;
use App\Jobs\UpdateSearchIndexForEntity;
use App\Models\Image;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([UpdateSearchIndexForEntity::class]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->user = User::factory()->create(['slug' => 'rarity'])->fresh();
    }

    private function save(array $input)
    {
        $this->actingAs($this->user)->call('POST', '/api/web/account/settings/save/rarity', $input + [
            'display_name' => 'Sweetie Belle',
            'slug' => 'sweetie-belle',
            'bio' => 'Hello',
            'can_see_explicit_content' => 'false',
            'uses_gravatar' => 'true',
            'gravatar' => 'sweetie@example.com',
            'notifications' => '[]',
        ]);
    }

    public function testTheBioCanBeEmpty()
    {
        $this->save(['bio' => '']);

        $this->assertResponseOk();
        $user = $this->user->fresh();
        $this->assertSame('Sweetie Belle', $user->display_name);
        $this->assertSame('sweetie-belle', $user->slug);
        $this->assertSame('', $user->bio);
    }

    public function testSavingWithoutANewAvatarKeepsTheCurrentOne()
    {
        $image = new Image();
        $image->forceFill([
            'uploaded_by' => $this->user->id,
            'size' => 1,
            'filename' => 'avatar.png',
            'extension' => 'png',
            'mime' => 'image/png',
            'hash' => md5('avatar'),
        ])->save();
        $this->user->forceFill(['uses_gravatar' => false, 'avatar_id' => $image->id])->save();

        $this->save(['uses_gravatar' => 'false']);

        $this->assertResponseOk();
        $this->assertSame($image->id, $this->user->fresh()->avatar_id);
        $this->assertFalse($this->user->fresh()->uses_gravatar);
    }
}
