<?php

use Illuminate\Support\Facades\Route;

Route::get('/lv/hello', fn () => response('Hello from Laravel ' . app()->version() . ' inside Exponential', 200, ['X-Laravel' => '1']));
Route::get('/lv/json', fn () => ['translated' => __('passwords.reset'), 'session' => session()->getId() !== null, 'helper' => (new ReflectionFunction('__'))->getFileName()]);
Route::get('/lv/fail', function () {
    throw new RuntimeException('Laravel failure inside the platform process');
});
