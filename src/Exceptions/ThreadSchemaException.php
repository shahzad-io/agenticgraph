<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Exceptions;

/**
 * The thread state does not fit its schema. $reason is `invalid` (a rule failed, or the state is not JSON),
 * `unknown_field` (a top-level key that defaults() does not list), `too_large` (over threads.max_bytes) or
 * `schema_newer` (the stored row was saved by newer code). $field is the dot path of the failed rule, if there is one.
 */
final class ThreadSchemaException extends ThreadException
{
    public function __construct(
        public readonly string $threadId,
        public readonly string $reason,
        public readonly ?string $field = null,
        string $detail = '',
    ) {
        parent::__construct(trim(sprintf(
            'Thread %s: %s%s. %s',
            $threadId,
            str_replace('_', ' ', $reason),
            $field === null ? '' : " (field {$field})",
            $detail,
        )));
    }
}
