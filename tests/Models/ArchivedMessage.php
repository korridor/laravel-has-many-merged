<?php

declare(strict_types=1);

namespace Korridor\LaravelHasManyMerged\Tests\Models;

/**
 * A message model whose table lives in another schema (an attached SQLite database in the tests).
 */
class ArchivedMessage extends Message
{
    /**
     * The table associated with the model, qualified with the schema.
     *
     * @var string
     */
    protected $table = 'archive.messages';
}
