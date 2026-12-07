<?php

namespace App\Services\Files;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A live lock held by someone else.
 *
 * Its own type rather than a bare RuntimeException so a caller can distinguish
 * "you may not write now, try later" (423) from a genuine fault (500) without
 * parsing a message. Extends HttpException so a Laravel controller that lets it
 * escape still produces 423 rather than 500.
 */
final class FileLocked extends \Symfony\Component\HttpKernel\Exception\HttpException
{
    public function __construct(string $message, int $status = 423)
    {
        parent::__construct($status, $message);
    }
}
