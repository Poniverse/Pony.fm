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
use App\Models\Album;
use App\Models\Genre;
use App\Models\Track;
use App\Models\TrackType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class AlbumTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([UpdateSearchIndexForEntity::class]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->user = User::factory()->create()->fresh();
    }

    private function createTrack(array $attributes = []): Track
    {
        return Track::factory()->create($attributes + [
            'user_id' => $this->user->id,
            'published_at' => now(),
        ])->fresh();
    }

    private function postAlbum(array $input = []): void
    {
        // The same fields the album editor sends.
        $this->actingAs($this->user)->call('POST', '/api/web/albums/create', $input + [
            'title' => 'Songs for Gala',
            'description' => 'Best night ever',
            'track_ids' => '',
            'user_id' => (string) $this->user->id,
        ]);
    }

    private function createAlbum(array $input = []): Album
    {
        $this->postAlbum($input);
        $this->assertResponseOk();

        return Album::findOrFail($this->body()['id']);
    }

    private function editAlbum(Album $album, array $input = []): void
    {
        $this->actingAs($this->user)->call('POST', "/api/web/albums/edit/{$album->id}", $input + [
            'title' => $album->title,
            'description' => $album->description,
            'track_ids' => $album->tracks()->pluck('id')->implode(','),
        ]);
    }

    private function body(): array
    {
        return json_decode($this->response->getContent(), true);
    }

    private function assertAlbumHasTracks(Album $album, array $tracks): void
    {
        $album = $album->fresh();
        $this->assertSame(array_column($tracks, 'id'), $album->tracks->pluck('id')->all());
        $this->assertSame(
            $tracks === [] ? [] : range(1, count($tracks)),
            $album->tracks->pluck('track_number')->map(fn ($number) => (int) $number)->all()
        );
        $this->assertSame(count($tracks), (int) $album->track_count);
    }

    public function testAnAlbumCanBeCreatedWithSeveralTracks()
    {
        $first = $this->createTrack();
        $second = $this->createTrack();
        $third = $this->createTrack();

        $album = $this->createAlbum(['track_ids' => "{$third->id},{$first->id},{$second->id}"]);

        $this->assertSame('Songs for Gala', $album->title);
        $this->assertSame('Best night ever', $album->description);
        $this->assertSame($this->user->id, $album->user_id);
        $this->assertAlbumHasTracks($album, [$third, $first, $second]);
    }

    public function testTheDescriptionCanBeEmpty()
    {
        $album = $this->createAlbum(['description' => '']);
        $this->assertSame('', $album->description);

        $this->editAlbum($album, ['title' => 'Winter Wrap Up']);
        $this->assertResponseOk();
        $this->assertSame('Winter Wrap Up', $album->fresh()->title);
        $this->assertSame('', $album->fresh()->description);
    }

    public function testAnAlbumCanBeCreatedWithoutTracks()
    {
        $this->assertAlbumHasTracks($this->createAlbum(), []);
    }

    public function testATitleIsRequired()
    {
        $this->postAlbum(['title' => '']);

        $this->assertResponseStatus(400);
        $this->assertArrayHasKey('title', $this->body()['errors']);
        $this->assertSame(0, Album::count());
    }

    public function testTheCoverCanBeAJpeg()
    {
        $path = tempnam(sys_get_temp_dir(), 'cover');
        exec('convert -size 400x400 xc:purple jpeg:'.escapeshellarg($path), $output, $status);
        $this->assertSame(0, $status);
        $cover = fn () => new \Illuminate\Http\UploadedFile($path, 'cover.jpg', 'image/jpeg', null, true);

        $this->actingAs($this->user)->call('POST', '/api/web/albums/create', [
            'title' => 'Songs for Gala',
            'description' => '',
            'track_ids' => '',
            'user_id' => (string) $this->user->id,
        ], [], ['cover' => $cover()]);
        $this->assertResponseOk();
        $album = Album::findOrFail($this->body()['id']);
        $this->assertNotNull($album->cover_id);

        $this->call('POST', "/api/web/albums/edit/{$album->id}", [
            'title' => 'Songs for Gala',
            'description' => '',
            'track_ids' => '',
        ], [], ['cover' => $cover()]);
        $this->assertResponseOk();
        unlink($path);
    }

    public function testTracksCanBeAddedReorderedAndRemoved()
    {
        $first = $this->createTrack();
        $second = $this->createTrack();
        $album = $this->createAlbum(['track_ids' => (string) $first->id]);

        $this->editAlbum($album, ['track_ids' => "{$second->id},{$first->id}"]);
        $this->assertResponseOk();
        $this->assertAlbumHasTracks($album, [$second, $first]);

        $this->editAlbum($album, ['track_ids' => '']);
        $this->assertResponseOk();
        $this->assertAlbumHasTracks($album, []);
        $this->assertNull($first->fresh()->album_id);
    }

    public function testMovingATrackUpdatesTheAlbumItLeaves()
    {
        $first = $this->createTrack();
        $second = $this->createTrack();
        $old = $this->createAlbum(['track_ids' => "{$first->id},{$second->id}"]);

        $new = $this->createAlbum(['track_ids' => (string) $first->id]);

        $this->assertAlbumHasTracks($new, [$first]);
        $this->assertAlbumHasTracks($old, [$second]);
    }

    private function editTrack(Track $track, string $albumId): void
    {
        $this->actingAs($this->user)->call('POST', "/api/web/tracks/edit/{$track->id}", [
            'title' => $track->title,
            'license_id' => DB::table('licenses')->value('id'),
            'genre_id' => Genre::firstOrCreate(['name' => 'Ambient', 'slug' => 'ambient'])->id,
            'track_type_id' => TrackType::ORIGINAL_TRACK,
            'album_id' => $albumId,
            'is_explicit' => 'false',
            'is_downloadable' => 'true',
            'is_listed' => 'true',
        ]);
    }

    public function testATrackCanChangeAlbumsFromTheTrackEditor()
    {
        $first = $this->createTrack();
        $second = $this->createTrack();
        $third = $this->createTrack();
        $old = $this->createAlbum(['track_ids' => "{$first->id},{$second->id}"]);
        $new = $this->createAlbum(['track_ids' => (string) $third->id]);

        $this->editTrack($first, (string) $new->id);
        $this->assertResponseOk();
        $this->assertAlbumHasTracks($old, [$second]);
        $this->assertAlbumHasTracks($new, [$third, $first]);

        $this->editTrack($third, '');
        $this->assertResponseOk();
        $this->assertAlbumHasTracks($new, [$first]);
        $this->assertNull($third->fresh()->album_id);
    }

    public function testATrackCannotBePutInSomeoneElsesAlbum()
    {
        $track = $this->createTrack();
        $album = Album::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->editTrack($track, (string) $album->id);

        $this->assertResponseStatus(400);
        $this->assertArrayHasKey('album_id', $this->body()['errors']);
        $this->assertNull($track->fresh()->album_id);
    }

    public function testInvalidTracksAreRejected()
    {
        $album = $this->createAlbum();

        foreach (['999999', 'abc', '99999999999999999999'] as $trackIds) {
            $this->postAlbum(['track_ids' => $trackIds]);
            $this->assertResponseStatus(400);
            $this->assertArrayHasKey('track_ids', $this->body()['errors']);

            $this->editAlbum($album, ['track_ids' => $trackIds]);
            $this->assertResponseStatus(400);
            $this->assertArrayHasKey('track_ids', $this->body()['errors']);
        }
        $this->assertSame(1, Album::count());
    }

    public function testSomeoneElsesTracksCannotBeTaken()
    {
        $track = $this->createTrack(['user_id' => User::factory()->create()->id]);
        $album = $this->createAlbum();

        $this->postAlbum(['track_ids' => (string) $track->id]);
        $this->assertResponseStatus(400);

        $this->editAlbum($album, ['track_ids' => (string) $track->id]);
        $this->assertResponseStatus(400);
        $this->assertNull($track->fresh()->album_id);
    }

    public function testTracksAlreadyInAnAlbumCanStayWhoeverOwnsThem()
    {
        $album = $this->createAlbum();
        $track = $this->createTrack(['user_id' => User::factory()->create()->id]);
        $track->forceFill(['album_id' => $album->id, 'track_number' => 1])->save();

        $this->editAlbum($album, ['title' => 'Winter Wrap Up']);

        $this->assertResponseOk();
        $this->assertAlbumHasTracks($album, [$track]);
    }
}
