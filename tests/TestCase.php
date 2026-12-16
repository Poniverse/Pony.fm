<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Laravel\BrowserKitTesting\TestCase as BaseTestCase;
use Storage;

/**
 * Pony.fm - A community for pony fan music.
 * Copyright (C) 2015 Feld0.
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
class TestCase extends BaseTestCase
{
    /**
     * The base URL to use while testing the application.
     *
     * @var string
     */
    protected $baseUrl = 'http://ponyfm-testing.poni';

    /**
     * The Pony.fm user used in tests.
     *
     * @var User
     */
    protected $user = null;

    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('testing-datastore');
        parent::tearDown();
    }

    /**
     * Returns an object for testing file uploads using the given file from
     * tests/fixtures.
     * In a test, to "attach" a file to the `track` field, call the following:.
     *
     *      $this->call('POST', '/api/v1/tracks', [], [], ['track' => $file]);
     *      // then, deal with the response
     *
     * Adapted from: http://laravel.io/forum/03-09-2014-unit-test-progressive-unit-test-for-uploaded-files-with-validation?page=1#reply-27008
     *
     * @param $filename
     * @return \Symfony\Component\HttpFoundation\File\UploadedFile
     */
    public function getTestFileForUpload($filename)
    {
        Storage::disk('local')->makeDirectory('testing-datastore/tmp');
        // Uploads get moved, so hand over a copy and leave the fixture alone.
        copy(base_path("tests/fixtures/{$filename}"), storage_path("app/testing-datastore/tmp/{$filename}"));

        return new \Illuminate\Http\UploadedFile(storage_path("app/testing-datastore/tmp/{$filename}"), $filename, null, null, true);
    }

    /**
     * Helper function for testing file uploads to the API.
     *
     * @param array $parameters
     * @param array $files
     */
    protected function callUploadWithParameters(array $parameters, array $files = [])
    {
        Bus::fake([
            \App\Jobs\EncodeTrackFile::class,
            \App\Jobs\UpdateSearchIndexForEntity::class,
        ]);
        $this->user = User::factory()->create();

        $file = $this->getTestFileForUpload('ponyfm-test.flac');

        $this->actingAs($this->user)
             ->call('POST', '/api/web/tracks/upload', $parameters, [], array_merge(['track' => $file], $files));

        $this->assertResponseStatus(200);

        Bus::assertDispatched(\App\Jobs\EncodeTrackFile::class);
        Bus::assertDispatched(\App\Jobs\UpdateSearchIndexForEntity::class);
    }
}
