<?php

namespace App\Exceptions;

use RuntimeException;

/** Üretim iptal edildi ya da yerine yeni bir çalışma başlatıldı. */
class ContentCancelled extends RuntimeException {}
