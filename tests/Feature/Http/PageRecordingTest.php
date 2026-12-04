<?php

use Illuminate\Support\Facades\File;

it("keeps no record of the pages it shows for Inertia's DevTools, even when it runs from source", function () {
    $recordings = sys_get_temp_dir().'/prism-devtools-'.uniqid();
    config(['inertia.devtools.storage.path' => $recordings]);
    app()->detectEnvironment(fn (): string => 'local');
    onboardedAccount();

    $this->get(route('dashboard'))->assertOk();

    expect(File::exists($recordings))->toBeFalse();

    File::deleteDirectory($recordings);
});
