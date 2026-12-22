<?php

use App\Providers\AppServiceProvider;
use App\Services\DesktopDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->databasePath = tempnam(sys_get_temp_dir(), 'prism-database-');

    // The way NativePHP sets the connection up, for this process and for another one using the same file.
    foreach ([DesktopDatabase::CONNECTION, 'other_process'] as $connection) {
        config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => $this->databasePath, 'prefix' => '', 'foreign_key_constraints' => true]]);
    }

    DB::connection(DesktopDatabase::CONNECTION)->statement('PRAGMA journal_mode=WAL');
    Schema::connection(DesktopDatabase::CONNECTION)->create('items', fn ($table) => $table->id());
    DB::connection('other_process')->statement('PRAGMA busy_timeout=0');
});

afterEach(function () {
    DB::purge(DesktopDatabase::CONNECTION);
    DB::purge('other_process');
    array_map(fn (string $suffix) => @unlink($this->databasePath.$suffix), ['', '-shm', '-wal']);
});

it('keeps another process from writing between a transaction\'s first read and its write', function () {
    app(DesktopDatabase::class)->waitForOtherProcesses();
    $database = DB::connection(DesktopDatabase::CONNECTION);
    $otherProcessWasBlocked = false;

    $database->transaction(function () use ($database, &$otherProcessWasBlocked): void {
        $database->table('items')->count();

        // This is the write that used to make the transaction's own write fail with "database is locked".
        try {
            DB::connection('other_process')->table('items')->insert(['id' => 1]);
        } catch (PDOException) {
            $otherProcessWasBlocked = true;
        }

        $database->table('items')->insert(['id' => 2]);
    });

    expect($otherProcessWasBlocked)->toBeTrue()
        ->and($database->table('items')->pluck('id')->all())->toBe([2])
        ->and($database->scalar('PRAGMA busy_timeout'))->toBe(DesktopDatabase::BUSY_TIMEOUT_MILLISECONDS);
});

it('sets the desktop app\'s database up when the app starts, and leaves any other database alone', function (bool $isDesktopApp, ?string $transactionMode) {
    config(['nativephp-internal.running' => $isDesktopApp]);

    (new AppServiceProvider(app()))->boot();

    expect(DB::connection(DesktopDatabase::CONNECTION)->getConfig('transaction_mode'))->toBe($transactionMode);
})->with([
    'desktop app' => [true, 'IMMEDIATE'],
    'web version' => [false, null],
]);
