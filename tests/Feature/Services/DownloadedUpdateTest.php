<?php

use App\Services\DownloadedUpdate;
use Illuminate\Support\Facades\File;

afterEach(function () {
    File::deleteDirectory($this->folder);
});

it('reads the version of the release the desktop shell has downloaded', function (string $fileName, string $version) {
    $this->folder = downloadedUpdate($fileName);

    expect(app(DownloadedUpdate::class)->version())->toBe($version);
})->with([
    'a macOS download' => ['PRism-0.2.0-arm64.zip', '0.2.0'],
    'a Windows download' => ['PRism-1.12.3-setup.exe', '1.12.3'],
]);

it('finds nothing while the desktop shell has not downloaded a release', function () {
    $this->folder = downloadedUpdate(fileName: null);

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
});

it('finds nothing in a copy that was built without the updater', function () {
    $this->folder = downloadedUpdate();
    File::delete($this->folder.'/app-update.yml');

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
});

it('finds nothing when the build does not say where the updater keeps its downloads', function () {
    $this->folder = downloadedUpdate();
    File::put($this->folder.'/app-update.yml', "owner: acme\nrepo: prism\nprovider: github\n");

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
});

it('finds nothing when the downloaded file is gone', function () {
    $this->folder = downloadedUpdate('PRism-0.2.0-arm64.zip');
    File::delete($this->folder.'/cache/prism-updater/pending/PRism-0.2.0-arm64.zip');

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
});

it('finds nothing when what the updater wrote down cannot be read', function (string $updateInfo) {
    $this->folder = downloadedUpdate();
    File::put($this->folder.'/cache/prism-updater/pending/update-info.json', $updateInfo);

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
})->with([
    'not JSON' => ['half a fi'],
    'no file name' => ['{"sha512": "checksum"}'],
]);

it('finds nothing when the downloaded file is not named after a version', function () {
    $this->folder = downloadedUpdate('update.zip');

    expect(app(DownloadedUpdate::class)->version())->toBeNull();
});
