<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The desktop app's SQLite database, which several processes use at once: the web server, a worker per queue and
 * the scheduler.
 */
class DesktopDatabase
{
    /**
     * The connection NativePHP sets up when the app runs as a desktop app.
     */
    public const CONNECTION = 'nativephp';

    /**
     * How long a process waits for another one to finish writing.
     */
    public const BUSY_TIMEOUT_MILLISECONDS = 5000;

    /**
     * Take the write lock at the start of every transaction, so processes wait for each other.
     *
     * By default SQLite only takes it at a transaction's first write. When another process wrote after the
     * transaction's first read, that fails with "database is locked" straight away, however long it may wait.
     * Laravel's queue reads and then writes in one transaction to take a job and to remove a finished one, so
     * finished jobs stayed behind and were reported as failed half an hour later.
     */
    public function waitForOtherProcesses(): void
    {
        config([
            'database.connections.'.self::CONNECTION.'.busy_timeout' => self::BUSY_TIMEOUT_MILLISECONDS,
            'database.connections.'.self::CONNECTION.'.transaction_mode' => 'IMMEDIATE',
        ]);

        // NativePHP has already opened the connection, without these settings.
        DB::purge(self::CONNECTION);
    }
}
