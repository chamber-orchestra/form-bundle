<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Psr\Log\AbstractLogger;

/** Collects SQL statements reported by the DBAL logging middleware. */
final class SqlCollector extends AbstractLogger
{
    /** @var list<string> */
    public array $statements = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql']) && \is_string($context['sql'])) {
            $this->statements[] = $context['sql'];
        }
    }
}
