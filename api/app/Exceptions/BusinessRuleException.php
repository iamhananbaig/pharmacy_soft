<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A business rule was broken (insufficient stock, credit limit, …).
 * Always a 422 with `{ message, errors? }` — never a 500.
 */
class BusinessRuleException extends Exception
{
    public function __construct(string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            array_filter(['message' => $this->getMessage(), 'errors' => $this->errors ?: null]),
            422,
        );
    }
}
