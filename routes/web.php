<?php

use Illuminate\Support\Facades\Route;

// Vue SPA: API dışındaki tüm yollar arayüze gider
Route::view('/{any?}', 'app')->where('any', '^(?!api|storage|up).*$');
