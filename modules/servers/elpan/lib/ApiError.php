<?php

declare(strict_types=1);

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

namespace Elpan\Whmcs;

/**
 * A request the server refused or never answered. `status` is the HTTP
 * status, 0 when there was no answer.
 */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * What WHMCS shows: the status, then the server's message.
     */
    public function describe(): string
    {
        return $this->status === 0
            ? $this->getMessage()
            : \sprintf('Elpan answered %d: %s', $this->status, $this->getMessage());
    }
}
