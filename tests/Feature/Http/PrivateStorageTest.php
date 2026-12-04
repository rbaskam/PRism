<?php

use Illuminate\Support\Facades\Route;

it('has no route that serves or replaces the files the app keeps to itself, such as the installation\'s key', function () {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();

    $this->get('/storage/installation.key')->assertNotFound();
    $this->put('/storage/installation.key')->assertNotFound();
});
