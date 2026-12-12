<?php

use App\Http\Controllers\Api\ContentController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\MusicController;
use App\Http\Controllers\Api\TemplateController;
use Illuminate\Support\Facades\Route;

Route::get('meta', [MetaController::class, 'meta']);
Route::post('ideas', [MetaController::class, 'ideas']);
Route::get('voices/elevenlabs', [MetaController::class, 'elevenlabsVoices']);

Route::post('templates/preview', [TemplateController::class, 'preview']);
Route::post('templates/preview-video', [TemplateController::class, 'previewVideo']);
Route::post('templates/{template}/analyze', [TemplateController::class, 'analyze']);
Route::apiResource('templates', TemplateController::class);

Route::post('contents/{content}/voice', [ContentController::class, 'revoice']);
Route::post('contents/{content}/cancel', [ContentController::class, 'cancel']);
Route::post('contents/{content}/render', [ContentController::class, 'render']);
Route::post('contents/{content}/regenerate', [ContentController::class, 'regenerate']);
Route::post('contents/{content}/scenes/{index}/image', [ContentController::class, 'regenerateScene'])->whereNumber('index');
Route::apiResource('contents', ContentController::class);

Route::apiResource('music', MusicController::class)->only(['index', 'store', 'destroy'])->parameters(['music' => 'music']);
