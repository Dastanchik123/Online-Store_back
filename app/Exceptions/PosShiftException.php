<?php

namespace App\Exceptions;

use RuntimeException;

/** Операция со сменой невозможна; текст показывается кассиру как есть. */
class PosShiftException extends RuntimeException
{
    // code shift_closed — касса забывает свою смену и предлагает открыть новую
    public function __construct(string $message, private int $status = 422, private ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function render()
    {
        return response()->json(array_filter(['message' => $this->getMessage(), 'code' => $this->errorCode]), $this->status);
    }
}
