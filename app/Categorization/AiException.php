<?php

declare(strict_types=1);

namespace App\Categorization;

use RuntimeException;

final class AiException extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self(__('AI is not set up: add GEMINI_API_KEY to the .env file.'));
    }

    public static function unreachable(): self
    {
        return new self(__('Gemini could not be reached. Try again later.'));
    }

    public static function limitReached(): self
    {
        return new self(__('The free Gemini limit has been reached. Try again later.'));
    }

    public static function rejected(int $status): self
    {
        return new self(__('Gemini refused the request (error :status). Check the API key and model in the .env file.', ['status' => $status]));
    }

    public static function unreadable(): self
    {
        return new self(__('Gemini returned an answer the app could not read. Try again.'));
    }
}
