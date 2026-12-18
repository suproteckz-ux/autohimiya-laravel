<?php

namespace App\Exceptions;

/**
 * Thrown when an AI spend limit is reached.
 * The `period` property tells the caller which kind of limit fired:
 *   'daily'        — daily spend cap reached; retry tomorrow may be valid.
 *   'monthly'      — monthly cap reached; never retry within the same month.
 *   'unconfigured' — auto generation requires a positive budget but none is set.
 */
class BudgetLimitException extends \RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly string $period = 'daily', // 'daily' | 'monthly' | 'unconfigured'
    ) {
        parent::__construct($message);
    }
}
