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

namespace App\Traits;

use App\Models\Album;
use App\Models\Track;
use Illuminate\Support\Facades\Gate;

/**
 * Reads the comma-separated track_ids field sent by the album editor.
 */
trait ParsesAlbumTrackIds
{
    /**
     * @param string|null $input
     * @param Album|null $album the album being edited, if there is one
     * @return int[]|null null if any of the tracks can't go in the album
     */
    private function parseTrackIds($input, ?Album $album = null): ?array
    {
        $trackIds = [];
        foreach (explode(',', $input ?? '') as $trackId) {
            $trackId = trim($trackId);
            if ($trackId === '') {
                continue;
            }

            // Postgres throws an error on anything that doesn't fit the column.
            $trackId = filter_var($trackId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
            if ($trackId === false) {
                return null;
            }
            $trackIds[$trackId] = $trackId;
        }

        $tracks = Track::whereIn('id', $trackIds)->get();
        if ($tracks->count() !== count($trackIds)) {
            return null;
        }

        foreach ($tracks as $track) {
            // Imported albums can hold other people's tracks, so those may stay.
            $alreadyInAlbum = $album !== null && $track->album_id == $album->id;
            if (! $alreadyInAlbum && Gate::denies('edit', $track)) {
                return null;
            }
        }

        return array_values($trackIds);
    }
}
