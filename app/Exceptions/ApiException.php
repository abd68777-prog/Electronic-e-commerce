<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Business error rendered as {code, message, details}.
 * `message` is translated from lang/{locale}/errors.php by its code.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus = 400,
        public readonly array $details = [],
        ?string $message = null,
    ) {
        parent::__construct($message ?? $errorCode);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function make(string $code, int $status = 400, array $details = []): self
    {
        return new self($code, $status, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function respond(string $code, int $status, array $details = [], ?string $message = null): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => $message ?? __('errors.'.$code),
            'details' => (object) $details,
        ], $status);
    }

    public function render(): JsonResponse
    {
        $message = $this->getMessage() !== $this->errorCode ? $this->getMessage() : null;

        return self::respond($this->errorCode, $this->httpStatus, $this->details, $message);
    }
}
