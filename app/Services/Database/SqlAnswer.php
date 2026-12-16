<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final readonly class SqlAnswer
{
    public const LATE = 'late';

    public const CHANGES = 'changes';

    public const COMMAND = 'command';

    public const TOO_BIG = 'too big';

    public const TOO_OLD = 'too old';

    public const SIGN_IN = 'sign in';

    public const REFUSED = 'refused';

    public const MOVED = 'moved';

    public const TOO_MUCH = 'too much';

    public const STOPPED = 'stopped';

    private const OPENS = ['BEGIN', 'START', 'START TRANSACTION'];

    private const CLOSES = ['COMMIT', 'ROLLBACK', 'END', 'ABORT'];

    /**
     * @param  list<SqlResult>  $results
     */
    public function __construct(
        public array $results = [],
        public ?string $trouble = null,
        public ?string $error = null,
        public ?string $notices = null,
        public bool $cut = false,
    ) {}

    public function failed(): bool
    {
        return $this->trouble !== null;
    }

    public function found(): bool
    {
        $asked = collect($this->results)->first(fn(SqlResult $result): bool => $result->columns !== null || $result->verb === 'SELECT');

        return $asked !== null && $asked->rows !== [];
    }

    public function leftOpen(): bool
    {
        $verbs = array_filter(array_column($this->results, 'verb'), fn(?string $verb): bool => in_array($verb, [...self::OPENS, ...self::CLOSES], true));

        return in_array(end($verbs), self::OPENS, true);
    }
}
