<?php

use Illuminate\Support\Facades\Route;

Route::get('/up', fn() => response()->json(['status' => 'ok']));

// Dynamic PWA Manifest syncing theme_color and background_color
Route::get('/manifest.json', function (\Illuminate\Http\Request $request) {
    $theme = $request->query('theme');
    $manifestPath = public_path('js/manifest.json');
    $manifest = file_exists($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : [];
    if (!is_array($manifest)) {
        $manifest = [];
    }

    if ($theme === 'dark') {
        $manifest['theme_color'] = '#121212';
        $manifest['background_color'] = '#121212';
    } elseif ($theme === 'light') {
        $manifest['theme_color'] = '#FFFFFF';
        $manifest['background_color'] = '#FFFFFF';
    } else {
        $manifest['theme_color'] = $manifest['theme_color'] ?? '#7B1FA2';
        $manifest['background_color'] = $manifest['background_color'] ?? '#121212';
    }

    return response()->json($manifest)
        ->header('Content-Type', 'application/manifest+json; charset=utf-8')
        ->header('Cache-Control', 'no-cache, must-revalidate');
});

Route::get('/service-worker.js', function () {
    $path = public_path('service-worker.js');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200)
        ->header('Content-Type', 'application/javascript; charset=utf-8')
        ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
        ->header('Service-Worker-Allowed', '/');
});

Route::get('/offline.html', function () {
    $path = public_path('offline.html');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200)
        ->header('Content-Type', 'text/html; charset=utf-8')
        ->header('Cache-Control', 'no-cache, must-revalidate');
});

Route::get('/{vue_capture?}', fn() => view('welcome'))
    ->where('vue_capture', '(?!sad_spa(?:/|$))[\/\w\.-]*');

