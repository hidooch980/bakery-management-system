<?php

namespace App\Support\Records;

use RuntimeException;

/**
 * ویرایش یا حذفی که انجام نمی‌شود، با پیامی که مدیر می‌فهمد.
 *
 * `code` به اپ می‌گوید چه کاری از دستش برمی‌آید: مثلاً `locked` با
 * `action` یعنی «اول تسویه را ابطال کن».
 */
class EditRefused extends RuntimeException
{
    public function __construct(
        string $message,
        public int $status = 409,
        public string $reasonCode = 'refused',
        public ?array $action = null,
        public array $extra = [],
    ) {
        parent::__construct($message);
    }
}
