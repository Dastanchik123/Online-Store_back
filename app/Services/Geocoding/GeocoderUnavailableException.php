<?php

namespace App\Services\Geocoding;

use RuntimeException;

/** Сервис геокодирования не ответил (сеть, таймаут, лимит запросов). */
class GeocoderUnavailableException extends RuntimeException
{
}
