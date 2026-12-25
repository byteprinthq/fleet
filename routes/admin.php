<?php

use Fleet\EndController;
use Fleet\LabelController;
use Fleet\ListController;
use Fleet\RunController;
use Illuminate\Support\Facades\Route;

// /api/admin/extensions/fleet: administrators only, the panel sees to it.
Route::get('/about', [ListController::class, 'about']);
Route::get('/servers', [ListController::class, 'servers']);
Route::get('/states', [ListController::class, 'states']);
Route::get('/people', [ListController::class, 'people']);

Route::post('/labels', [LabelController::class, 'create']);
Route::put('/labels/{label}', [LabelController::class, 'change'])->whereNumber('label');
Route::delete('/labels/{label}', [LabelController::class, 'delete'])->whereNumber('label');
Route::post('/labelled', [LabelController::class, 'put']);
Route::post('/views', [LabelController::class, 'keep']);
Route::delete('/views/{view}', [LabelController::class, 'forget'])->whereNumber('view');

Route::get('/runs', [RunController::class, 'history']);
Route::post('/runs', [RunController::class, 'plan']);
Route::get('/runs/{run}', [RunController::class, 'show'])->whereNumber('run');
Route::delete('/runs/{run}', [RunController::class, 'drop'])->whereNumber('run');
Route::post('/runs/{run}/begin', [RunController::class, 'begin'])->whereNumber('run');
Route::post('/runs/{run}/{what}', [RunController::class, 'steer'])->whereNumber('run')->whereIn('what', ['pause', 'go', 'stop']);
Route::post('/runs/{run}/again', [RunController::class, 'again'])->whereNumber('run');
Route::post('/runs/{run}/undo', [RunController::class, 'undo'])->whereNumber('run');

// End dates of servers.
Route::get('/ends', [EndController::class, 'index']);
Route::post('/ends', [EndController::class, 'set']);
Route::post('/ends/remove', [EndController::class, 'remove']);
