<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ScheduleVersionConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 409,
        public readonly array $context = [],
    ) {
        parent::__construct($message, $statusCode);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(array_merge([
            'message' => $this->getMessage(),
            'error_code' => $this->errorCode,
        ], $this->context), $this->statusCode);
    }
}
