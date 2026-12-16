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
use App\Models\Comment;
use App\Models\Favourite;
use App\Models\Follower;
use App\Models\Notification;
use App\Models\Playlist;
use App\Models\Track;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

/**
 * Comments, favourites and follows.
 */
class SocialTest extends TestCase
{
    use RefreshDatabase;

    private User $artist;
    private Track $track;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([UpdateSearchIndexForEntity::class]);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->artist = User::factory()->create()->fresh();
        $this->user = User::factory()->create()->fresh();
        $this->track = $this->createTrack();
        $this->actingAs($this->user);
    }

    private function createTrack(array $attributes = []): Track
    {
        return Track::factory()->create($attributes + ['user_id' => $this->artist->id, 'published_at' => now()])->fresh();
    }

    private function createAlbum(): Album
    {
        return Album::factory()->create(['user_id' => $this->artist->id])->fresh();
    }

    private function createPlaylist(bool $public = true): Playlist
    {
        $playlist = new Playlist();
        $playlist->forceFill([
            'user_id' => $this->artist->id, 'title' => 'Songs for Gala', 'description' => '', 'is_public' => $public,
        ])->save();

        return $playlist->fresh();
    }

    private function body(): array
    {
        return json_decode($this->response->getContent(), true);
    }

    private function comment(string $type, $id, string $content = 'Yay!'): void
    {
        $this->call('POST', "/api/web/comments/{$type}/{$id}", ['content' => $content]);
    }

    private function toggleFavourite(string $type, $id): void
    {
        $this->call('POST', '/api/web/favourites/toggle', ['type' => $type, 'id' => $id]);
    }

    private function toggleFollow(string $type, $id): void
    {
        $this->call('POST', '/api/web/follow/toggle', ['type' => $type, 'id' => $id]);
    }

    private function favouriteIds(string $type): array
    {
        $this->call('GET', "/api/web/favourites/{$type}");
        $this->assertResponseOk();

        return array_column($this->body()[$type], 'id');
    }

    private function notificationCount(User $user): int
    {
        return Notification::where('user_id', $user->id)->count();
    }

    // Comments

    public function testEverythingCanBeCommentedOn()
    {
        $targets = [
            'track' => $this->track,
            'album' => $this->createAlbum(),
            'playlist' => $this->createPlaylist(),
            'user' => $this->artist,
        ];

        foreach ($targets as $type => $target) {
            /** @var Model $target */
            $this->comment($type, $target->id, "Nice {$type}!");
            $this->assertResponseOk();
            $this->assertSame(1, (int) $target->fresh()->comment_count, $type);

            $this->call('GET', "/api/web/comments/{$type}/{$target->id}");
            $this->assertSame(1, $this->body()['count']);
            $this->assertSame("Nice {$type}!", $this->body()['list'][0]['content']);
            $this->assertSame($this->user->id, $this->body()['list'][0]['user']['id']);
        }

        $this->assertSame(4, $this->notificationCount($this->artist));
    }

    public function testACommentNeedsContent()
    {
        $this->comment('track', $this->track->id, '');

        $this->assertResponseStatus(400);
        $this->assertSame(0, Comment::count());
    }

    public function testCommentingOnYourOwnTrackDoesNotNotifyYou()
    {
        $this->actingAs($this->artist);
        $this->comment('track', $this->track->id);

        $this->assertResponseOk();
        $this->assertSame(0, $this->notificationCount($this->artist));
    }

    public function testOnlyVisibleThingsCanBeCommentedOn()
    {
        $this->comment('track', $this->createTrack(['published_at' => null])->id);
        $this->assertResponseStatus(403);
        $this->comment('playlist', $this->createPlaylist(false)->id);
        $this->assertResponseStatus(403);
        $this->comment('track', 9999);
        $this->assertResponseStatus(403);
        $this->comment('genre', 1);
        $this->assertResponseStatus(403);

        $this->assertSame(0, Comment::count());
    }

    public function testCommentsAreOnlyShownToPeopleWhoCanSeeTheirSubject()
    {
        $subjects = ['track' => $this->createTrack(['published_at' => null]), 'playlist' => $this->createPlaylist(false)];

        foreach ($subjects as $type => $subject) {
            $this->actingAs($this->artist);
            $this->comment($type, $subject->id);
            $this->assertResponseOk();
            $this->call('GET', "/api/web/comments/{$type}/{$subject->id}");
            $this->assertSame(1, $this->body()['count']);

            $this->actingAs($this->user)->call('GET', "/api/web/comments/{$type}/{$subject->id}");
            $this->assertResponseStatus(404);
        }
    }

    // Favourites

    public function testFavouritesCanBeToggled()
    {
        $targets = ['track' => $this->track, 'album' => $this->createAlbum(), 'playlist' => $this->createPlaylist()];

        foreach ($targets as $type => $target) {
            $this->toggleFavourite($type, $target->id);
            $this->assertResponseOk();
            $this->assertTrue($this->body()['is_favourited']);
            $this->assertSame(1, (int) $target->fresh()->favourite_count);
            $this->assertSame([$target->id], $this->favouriteIds($type.'s'));

            $this->toggleFavourite($type, $target->id);
            $this->assertFalse($this->body()['is_favourited']);
            $this->assertSame(0, (int) $target->fresh()->favourite_count);
            $this->assertSame([], $this->favouriteIds($type.'s'));
        }

        $this->assertSame(3, $this->notificationCount($this->artist));
    }

    public function testOnlyVisibleThingsCanBeFavourited()
    {
        $this->toggleFavourite('track', $this->createTrack(['published_at' => null])->id);
        $this->assertResponseStatus(403);
        $this->toggleFavourite('playlist', $this->createPlaylist(false)->id);
        $this->assertResponseStatus(403);
        $this->toggleFavourite('track', 9999);
        $this->assertResponseStatus(403);
        $this->toggleFavourite('track', $this->track->id.' OR 1=1');
        $this->assertResponseStatus(403);
        $this->toggleFavourite('genre', 1);
        $this->assertResponseStatus(403);

        $this->assertSame(0, Favourite::count());
    }

    public function testAFavouritePlaylistMadePrivateIsHiddenButCanBeRemoved()
    {
        $playlist = $this->createPlaylist();
        $this->toggleFavourite('playlist', $playlist->id);
        $playlist->forceFill(['is_public' => false])->save();

        $this->assertSame([], $this->favouriteIds('playlists'));
        $this->visit("/{$this->user->slug}/favourites")->dontSee('Songs for Gala');

        $this->toggleFavourite('playlist', $playlist->id);
        $this->assertResponseOk();
        $this->assertSame(0, Favourite::count());
    }

    public function testUnpublishedFavouritesAreHiddenOnArtistPages()
    {
        $unpublished = $this->createTrack(['title' => 'Secret Song', 'published_at' => null]);
        foreach ([$this->track, $unpublished] as $track) {
            (new Favourite())->forceFill(['user_id' => $this->user->id, 'track_id' => $track->id, 'created_at' => now()])->save();
        }

        $this->visit("/{$this->user->slug}/favourites")->see($this->track->title)->dontSee('Secret Song');
        $this->call('GET', "/api/web/artists/{$this->user->slug}/favourites");
        $this->assertSame([$this->track->id], array_column($this->body()['tracks'], 'id'));
    }

    // Follows

    public function testAnArtistCanBeFollowedAndUnfollowed()
    {
        $this->toggleFollow('artist', $this->artist->id);
        $this->assertResponseOk();
        $this->assertTrue($this->body()['is_followed']);
        $this->assertSame([$this->user->id], $this->artist->followers()->pluck('users.id')->all());
        $this->assertSame(1, $this->notificationCount($this->artist));

        $this->toggleFollow('artist', $this->artist->id);
        $this->assertFalse($this->body()['is_followed']);
        $this->assertSame(0, Follower::count());
    }

    public function testOnlyRealArtistsCanBeFollowed()
    {
        $this->toggleFollow('artist', 9999);
        $this->assertResponseStatus(403);
        $this->toggleFollow('playlist', $this->createPlaylist()->id);
        $this->assertResponseStatus(403);

        $this->assertSame(0, Follower::count());
    }
}
