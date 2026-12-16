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

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LinkPoniverseAccounts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'accounts:link-poniverse
                            {file : Every Poniverse account, one per line: its ID, a tab, and its username. Use php://stdin to read from standard input}
                            {--save : Save the links instead of only counting them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Links users from before accounts were linked by ID to the Poniverse account with their username';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $poniverseIds = $this->readPoniverseAccounts($this->argument('file'));

        if ($poniverseIds === null) {
            return 1;
        }

        $alreadyLinked = DB::table('oauth2_tokens')
            ->where('service', 'poniverse')
            ->pluck('external_user_id')
            ->flip();

        $usersByName = User::whereNotLinkedToPoniverse()
            ->where('is_archived', false)
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'username', 'track_count'])
            ->groupBy(fn ($user) => Str::lower((string) $user->username));

        $links = [];
        $ambiguous = $taken = $unmatched = $unmatchedWithTracks = 0;

        foreach ($usersByName as $username => $users) {
            $poniverseId = $poniverseIds[$username] ?? null;

            if ($poniverseId === null) {
                $unmatched += $users->count();
                $unmatchedWithTracks += $users->where('track_count', '>', 0)->count();
            } elseif ($poniverseId === false || $users->count() > 1) {
                $ambiguous += $users->count();
            } elseif ($alreadyLinked->has($poniverseId)) {
                $taken++;
            } else {
                $links[] = User::poniverseLink($users->first()->id, $poniverseId);
            }
        }

        $this->table(['Users without a link', 'Count'], [
            ['Can be linked', count($links)],
            ['Skipped: the Poniverse account is linked to another user', $taken],
            ['Skipped: several accounts share the username', $ambiguous],
            ['Skipped: no Poniverse account has the username', $unmatched],
            ['  of which have tracks', $unmatchedWithTracks],
        ]);

        if (! $this->option('save')) {
            $this->info('Nothing was saved. Run this again with --save to link them.');

            return 0;
        }

        DB::transaction(function () use ($links) {
            foreach (array_chunk($links, 500) as $chunk) {
                DB::table('oauth2_tokens')->insert($chunk);
            }
        });

        $this->info('Linked '.count($links).' users.');

        return 0;
    }

    /**
     * @param string $file
     * @return array|null Poniverse IDs by lowercase username, false for names that several accounts share, or null if the file can't be used
     */
    private function readPoniverseAccounts(string $file): ?array
    {
        $handle = @fopen($file, 'r');

        if ($handle === false) {
            $this->error("Can't open {$file}.");

            return null;
        }

        $ids = [];
        $lineNumber = 0;

        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
            [$id, $username] = array_pad(explode("\t", rtrim($line, "\r\n"), 2), 2, '');

            if (! ctype_digit($id) || $username === '' || ! mb_check_encoding($username, 'UTF-8')) {
                $this->error("Line {$lineNumber} isn't an ID, a tab and a username.");
                fclose($handle);

                return null;
            }

            $username = Str::lower($username);
            $ids[$username] = array_key_exists($username, $ids) ? false : (int) $id;
        }

        fclose($handle);

        if ($ids === []) {
            $this->error("{$file} is empty.");

            return null;
        }

        return $ids;
    }
}
