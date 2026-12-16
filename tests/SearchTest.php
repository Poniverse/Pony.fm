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
use App\Models\Album;
use App\Models\Playlist;
use App\Models\Track;
use App\Models\User;
use Elasticsearch\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Runs against a real Elasticsearch, in indices of its own.
 */
class SearchTest extends TestCase
{
    use RefreshDatabase;

    const INDEX = 'ponyfm-search-test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ponyfm.elasticsearch_index' => self::INDEX]);
        $this->deleteIndices();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->user = User::factory()->create(['display_name' => 'Octavia'])->fresh();
    }

    protected function tearDown(): void
    {
        $this->deleteIndices();
        parent::tearDown();
    }

    private function deleteIndices(): void
    {
        $this->app->make(Client::class)->indices()->delete(['index' => self::INDEX.'-*']);
    }

    private function search(string $query): array
    {
        $this->app->make(Client::class)->indices()->refresh(['index' => self::INDEX.'-*']);
        $this->call('GET', '/api/web/search', ['query' => $query]);
        $this->assertResponseOk();

        return array_map(
            fn (array $results) => array_column($results, 'id'),
            json_decode($this->response->getContent(), true)['results']
        );
    }

    private function createTrack(array $attributes = []): Track
    {
        return Track::factory()->create($attributes + ['user_id' => $this->user->id, 'published_at' => now()]);
    }

    private function createPlaylist(string $title): Playlist
    {
        $this->actingAs($this->user)->call('POST', '/api/web/playlists/create', [
            'title' => $title, 'is_public' => 'true', 'is_pinned' => 'false',
        ]);
        $this->assertResponseOk();

        return Playlist::findOrFail(json_decode($this->response->getContent(), true)['id']);
    }

    private function changeTrack(string $action, Playlist $playlist, Track $track): void
    {
        $this->call('POST', "/api/web/playlists/{$playlist->id}/{$action}-track", ['track_id' => $track->id]);
        $this->assertResponseOk();
    }

    public function testItFindsTracksByTitleAndArtist()
    {
        $track = $this->createTrack(['title' => 'Moonlit Serenade']);
        $this->createTrack(['title' => 'Something Else', 'user_id' => User::factory()->create(['display_name' => 'Vinyl'])->id]);

        $this->assertSame([$track->id], $this->search('moonlit')['tracks']);
        $this->assertSame([$track->id], $this->search('Moonlit Ser')['tracks']);
        $this->assertSame([$track->id], $this->search('octavia')['tracks']);
        $this->assertSame([], $this->search('discord')['tracks']);
    }

    public function testItFindsUsersAndAlbums()
    {
        $album = Album::factory()->create(['title' => 'Canterlot Nights', 'user_id' => $this->user->id]);
        $this->createTrack(['album_id' => $album->id]);
        $album->fresh()->save(); // recounts its tracks

        $this->assertSame([$this->user->id], $this->search('octavia')['users']);
        $this->assertSame([$album->id], $this->search('canterlot')['albums']);
    }

    public function testItHidesUnpublishedUnlistedAndDeletedTracks()
    {
        $this->createTrack(['title' => 'Moonlit One', 'published_at' => null]);
        $this->createTrack(['title' => 'Moonlit Two', 'is_listed' => false]);
        $deleted = $this->createTrack(['title' => 'Moonlit Three']);
        $this->assertSame([$deleted->id], $this->search('moonlit')['tracks']);

        $deleted->delete();

        $this->assertSame([], $this->search('moonlit')['tracks']);
    }

    public function testAPlaylistIsFoundAsSoonAsItHasATrack()
    {
        $playlist = $this->createPlaylist('Gala Favourites');
        $this->assertSame([], $this->search('gala')['playlists']);

        $this->changeTrack('add', $playlist, $this->createTrack(['title' => 'Moonlit Serenade']));

        $this->assertSame([$playlist->id], $this->search('gala')['playlists']);
        $this->assertSame([$playlist->id], $this->search('moonlit')['playlists']);
    }

    public function testRemovingTracksUpdatesThePlaylistInSearch()
    {
        $playlist = $this->createPlaylist('Gala Favourites');
        $tracks = [$this->createTrack(['title' => 'Moonlit Serenade']), $this->createTrack(['title' => 'Sunrise'])];
        $this->changeTrack('add', $playlist, $tracks[0]);
        $this->changeTrack('add', $playlist, $tracks[1]);

        $this->changeTrack('remove', $playlist, $tracks[0]);
        $this->assertSame([], $this->search('moonlit')['playlists']);
        $this->assertSame([$playlist->id], $this->search('gala')['playlists']);

        $this->changeTrack('remove', $playlist, $tracks[1]);
        $this->assertSame([], $this->search('gala')['playlists']);
    }

    public function testMakingAPlaylistPrivateRemovesItFromSearch()
    {
        $playlist = $this->createPlaylist('Gala Favourites');
        $this->changeTrack('add', $playlist, $this->createTrack());
        $this->changeTrack('add', $playlist, $this->createTrack());
        $this->assertSame([$playlist->id], $this->search('gala')['playlists']);

        $this->call('POST', "/api/web/playlists/edit/{$playlist->id}", [
            'title' => 'Gala Favourites', 'is_public' => 'false', 'is_pinned' => 'false',
        ]);

        $this->assertSame([], $this->search('gala')['playlists']);
    }

    public function testAnEmptySearchFindsNothing()
    {
        $this->createTrack();

        foreach (['/api/web/search', '/api/web/search?query='] as $url) {
            $this->call('GET', $url);
            $this->assertResponseOk();
        }
        $this->assertSame([], $this->search('')['tracks']);
    }
}
