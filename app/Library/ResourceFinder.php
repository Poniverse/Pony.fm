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

namespace App\Library;

use App\Models\Album;
use App\Models\Playlist;
use App\Models\Track;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Finds the things people can comment on, favourite and follow from the type
 * and ID in a request.
 */
class ResourceFinder
{
    const TYPES = [
        'track' => Track::class,
        'album' => Album::class,
        'playlist' => Playlist::class,
        'user' => User::class,
        'artist' => User::class,
    ];

    /**
     * @param mixed $type one of the keys in TYPES
     * @param mixed $id
     * @param User|null $viewer
     * @return Model|null null if it doesn't exist or the viewer may not see it
     */
    public static function findVisible($type, $id, ?User $viewer): ?Model
    {
        if (! is_string($type) || ! isset(self::TYPES[$type]) || filter_var($id, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        $resource = self::TYPES[$type]::find((int) $id);

        // Albums and users have no visibility rules of their own.
        if (($resource instanceof Track || $resource instanceof Playlist) && ! $resource->canView($viewer)) {
            return null;
        }

        return $resource;
    }
}
