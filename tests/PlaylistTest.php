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
use App\Models\Activity;
use App\Models\Playlist;
use App\Models\Track;
use App\Models\TrackFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class PlaylistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([UpdateSearchIndexForEntity::class]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->user = User::factory()->create()->fresh();
    }

    private function createPlaylist(array $input = []): Playlist
    {
        $this->actingAs($this->user)->call('POST', '/api/web/playlists/create', $input + [
            'title' => 'Songs for Gala',
            'description' => 'Best night ever',
            'is_public' => 'true',
            'is_pinned' => 'false',
        ]);
        $this->assertResponseOk();

        return Playlist::findOrFail($this->body()['id']);
    }

    private function createTrack(array $attributes = []): Track
    {
        $track = Track::factory()->create($attributes + ['published_at' => now()])->fresh();
        $file = new TrackFile();
        $file->forceFill([
            'track_id' => $track->id,
            'is_master' => true,
            'format' => 'MP3',
            'version' => $track->current_version,
        ])->save();
        File::ensureDirectoryExists(dirname($track->getFileFor('MP3')));
        File::put($track->getFileFor('MP3'), 'fake audio');

        return $track;
    }

    private function addTrack(Playlist $playlist, Track $track): void
    {
        $this->call('POST', "/api/web/playlists/{$playlist->id}/add-track", ['track_id' => $track->id]);
    }

    private function removeTrack(Playlist $playlist, Track $track): void
    {
        $this->call('POST', "/api/web/playlists/{$playlist->id}/remove-track", ['track_id' => $track->id]);
    }

    private function body(): array
    {
        return json_decode($this->response->getContent(), true);
    }

    private function logOut(): void
    {
        $this->app['auth']->guard()->logout();
    }

    private function trackIdsShown(Playlist $playlist): array
    {
        $this->call('GET', "/api/web/playlists/{$playlist->id}");
        $this->assertResponseOk();

        return array_column($this->body()['tracks'], 'id');
    }

    public function testAPlaylistCanBeCreatedAndPinned()
    {
        $playlist = $this->createPlaylist(['is_pinned' => 'true']);

        $this->assertSame('Songs for Gala', $playlist->title);
        $this->assertSame('songs-for-gala', $playlist->slug);
        $this->assertSame('Best night ever', $playlist->description);
        $this->assertSame($this->user->id, $playlist->user_id);
        $this->assertTrue($playlist->is_public);

        $this->call('GET', '/api/web/playlists/pinned');
        $this->assertSame([$playlist->id], array_column($this->body(), 'id'));
    }

    public function testATitleIsRequired()
    {
        $this->actingAs($this->user)->call('POST', '/api/web/playlists/create', [
            'title' => '',
            'is_public' => 'true',
            'is_pinned' => 'false',
        ]);

        $this->assertResponseStatus(400);
        $this->assertArrayHasKey('title', $this->body()['errors']);
        $this->assertSame(0, Playlist::count());
    }

    public function testTheOwnerCanEditAndUnpinAPlaylist()
    {
        $playlist = $this->createPlaylist(['is_pinned' => 'true']);

        $this->call('POST', "/api/web/playlists/edit/{$playlist->id}", [
            'title' => 'Winter Wrap Up',
            'description' => '',
            'is_public' => 'false',
            'is_pinned' => 'false',
        ]);

        $this->assertResponseOk();
        $playlist->refresh();
        $this->assertSame('Winter Wrap Up', $playlist->title);
        $this->assertSame('', $playlist->description);
        $this->assertFalse($playlist->is_public);
        $this->assertFalse($playlist->hasPinFor($this->user->id));
    }

    public function testTheOwnerCanDeleteAPlaylist()
    {
        $playlist = $this->createPlaylist(['is_pinned' => 'true']);

        $this->call('POST', "/api/web/playlists/delete/{$playlist->id}");

        $this->assertResponseOk();
        $this->assertNull(Playlist::find($playlist->id));
        $this->assertSame(0, DB::table('pinned_playlists')->count());
    }

    public function testOnlyTheOwnerCanChangeAPlaylist()
    {
        $playlist = $this->createPlaylist();
        $track = $this->createTrack();
        $this->addTrack($playlist, $track);
        $this->actingAs(User::factory()->create()->fresh());

        $this->call('POST', "/api/web/playlists/edit/{$playlist->id}", [
            'title' => 'Mine now', 'is_public' => 'true', 'is_pinned' => 'false',
        ]);
        $this->assertResponseStatus(403);
        $this->addTrack($playlist, $this->createTrack());
        $this->assertResponseStatus(403);
        $this->removeTrack($playlist, $track);
        $this->assertResponseStatus(403);
        $this->call('POST', "/api/web/playlists/delete/{$playlist->id}");
        $this->assertResponseStatus(403);

        $playlist = $playlist->fresh();
        $this->assertSame('Songs for Gala', $playlist->title);
        $this->assertSame([$track->id], $playlist->tracks->pluck('id')->all());
    }

    public function testAPrivatePlaylistIsHiddenFromOthers()
    {
        $playlist = $this->createPlaylist(['is_public' => 'false']);
        $url = "/api/web/playlists/{$playlist->id}";

        $this->call('GET', $url);
        $this->assertResponseOk();

        $this->actingAs(User::factory()->create()->fresh())->call('GET', $url);
        $this->assertResponseStatus(404);

        $this->logOut();
        $this->call('GET', $url);
        $this->assertResponseStatus(404);
    }

    public function testTheListShowsPublicPlaylistsWithMoreThanOneTrack()
    {
        $tracks = [$this->createTrack(), $this->createTrack()];
        $listed = $this->createPlaylist();
        $private = $this->createPlaylist(['is_public' => 'false']);
        $short = $this->createPlaylist();
        foreach ($tracks as $track) {
            $this->addTrack($listed, $track);
            $this->addTrack($private, $track);
        }
        $this->addTrack($short, $tracks[0]);

        $this->call('GET', '/api/web/playlists');

        $this->assertSame([$listed->id], array_column($this->body()['playlists'], 'id'));
    }

    public function testTracksKeepTheOrderTheyWereAddedIn()
    {
        $playlist = $this->createPlaylist();
        $tracks = [$this->createTrack(), $this->createTrack(), $this->createTrack()];
        foreach (array_reverse($tracks) as $track) {
            $this->addTrack($playlist, $track);
            $this->assertResponseOk();
        }

        $this->assertSame(array_reverse(array_column($tracks, 'id')), $this->trackIdsShown($playlist));
        $this->assertSame(3, $playlist->fresh()->track_count);
    }

    public function testATrackMissingAFormatDoesNotBreakThePage()
    {
        $playlist = $this->createPlaylist();
        $track = $this->createTrack();
        $this->addTrack($playlist, $track);

        // Only an MP3 exists, as for tracks the Opus backfill hasn't reached.
        $this->assertSame(['MP3'], $track->trackFiles->pluck('format')->all());
        $this->assertSame([$track->id], $this->trackIdsShown($playlist));
    }

    public function testATrackCanOnlyBeAddedOnce()
    {
        $playlist = $this->createPlaylist();
        $track = $this->createTrack();
        $this->addTrack($playlist, $track);

        $this->addTrack($playlist, $track);

        $this->assertResponseStatus(400);
        $this->assertSame(1, $playlist->fresh()->track_count);
    }

    public function testATrackAddedAfterARemovalGoesLast()
    {
        $playlist = $this->createPlaylist();
        $tracks = [$this->createTrack(), $this->createTrack(), $this->createTrack(), $this->createTrack()];
        foreach (array_slice($tracks, 0, 3) as $track) {
            $this->addTrack($playlist, $track);
        }

        $this->removeTrack($playlist, $tracks[0]);
        $this->addTrack($playlist, $tracks[3]);

        $this->assertSame(3, $playlist->fresh()->track_count);
        $positions = DB::table('playlist_track')->orderBy('position')->pluck('position', 'track_id');
        $this->assertSame([$tracks[1]->id, $tracks[2]->id, $tracks[3]->id], $positions->keys()->all());
        $this->assertCount(3, $positions->unique(), 'Two tracks share a position');
    }

    public function testSomeoneElsesUnpublishedTrackCannotBeAdded()
    {
        $playlist = $this->createPlaylist();
        $track = $this->createTrack(['published_at' => null]);

        $this->addTrack($playlist, $track);

        $this->assertResponseStatus(403);
        $this->assertSame(0, $playlist->tracks()->count());
    }

    public function testUnpublishedTracksAreOnlyShownToPeopleWhoCanSeeThem()
    {
        $playlist = $this->createPlaylist();
        $published = $this->createTrack();
        $unpublished = $this->createTrack([
            'title' => 'Secret Song', 'user_id' => $this->user->id, 'published_at' => null,
        ]);
        $this->addTrack($playlist, $published);
        $this->addTrack($playlist, $unpublished);

        $this->assertSame([$published->id, $unpublished->id], $this->trackIdsShown($playlist));
        $this->visit("/playlist/{$playlist->id}-{$playlist->slug}")->see('Secret Song');

        $this->logOut();
        $this->assertSame([$published->id], $this->trackIdsShown($playlist));
        $this->visit("/playlist/{$playlist->id}-{$playlist->slug}")->see($published->title)->dontSee('Secret Song');
    }

    public function testAnyoneCanDownloadAPublicPlaylist()
    {
        $playlist = $this->createPlaylist();
        $this->addTrack($playlist, $this->createTrack(['title' => 'Winter Wrap Up']));
        $this->addTrack($playlist, $this->createTrack(['title' => 'Not For Download', 'is_downloadable' => false]));
        $this->logOut();

        $zip = $this->download($playlist);

        $this->assertStringContainsString('Winter Wrap Up.mp3', $zip);
        $this->assertStringNotContainsString('Not For Download.mp3', $zip);
    }

    public function testUnpublishedTracksAreLeftOutOfDownloads()
    {
        $playlist = $this->createPlaylist();
        $this->addTrack($playlist, $this->createTrack(['title' => 'Winter Wrap Up']));
        $this->addTrack($playlist, $this->createTrack([
            'title' => 'Secret Song', 'user_id' => $this->user->id, 'published_at' => null,
        ]));

        $this->assertStringContainsString('Secret Song.mp3', $this->download($playlist));

        $this->actingAs(User::factory()->create()->fresh());
        $zip = $this->download($playlist);
        $this->assertStringContainsString('Winter Wrap Up.mp3', $zip);
        $this->assertStringNotContainsString('Secret Song', $zip);
    }

    private function download(Playlist $playlist): string
    {
        $this->call('GET', "/p{$playlist->id}/dl.mp3");
        $this->assertResponseOk();

        // The zip flushes as it goes, so collect it through a callback.
        $zip = '';
        ob_start(function (string $chunk) use (&$zip) {
            $zip .= $chunk;

            return '';
        });
        try {
            $this->response->baseResponse->sendContent();
        } finally {
            ob_end_clean();
        }

        return $zip;
    }

    public function testFollowersHearAboutPublicPlaylistsOnly()
    {
        $follower = User::factory()->create();
        DB::table('followers')->insert(['user_id' => $follower->id, 'playlist_id' => null, 'artist_id' => $this->user->id, 'created_at' => now()]);

        $this->createPlaylist(['is_public' => 'false']);
        $this->assertSame(0, Activity::count());
        $this->assertSame(0, DB::table('notifications')->count());

        $this->createPlaylist();
        $this->assertSame(1, DB::table('notifications')->where('user_id', $follower->id)->count());
    }
}
