<?php

namespace App\Exception;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ApiException extends HttpException
{
    /**
     * @param array<string, string|int|float> $params
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        int $statusCode = Response::HTTP_BAD_REQUEST,
        private readonly array $params = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($statusCode, $message, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string|int|float>
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
