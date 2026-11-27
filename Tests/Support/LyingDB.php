<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use estuaries\DB;
use Tests\Support\SqliteDB;

/**
 * A DB that reports success for a DELETE against chat_messages without
 * actually running it. CLAUDE.md: DB::delete()/update() answer whether the
 * STATEMENT EXECUTED, never whether a row matched — so a persistent write
 * failure that nonetheless "succeeds" is a real shape a bug (or a locked
 * table, or a stale connection) can take, and RetentionTest's fixture for
 * exactly that: Retention::confirm_progress() is what is supposed to catch
 * this, by re-reading the table rather than trusting the report.
 *
 * Everything else is delegated to a real Tests\Support\SqliteDB (final, so
 * this cannot extend it) so the rest of a retention pass behaves normally;
 * only delete() lies, and only for chat_messages.
 */
final class LyingDB extends DB
{
    public bool $lie = true;

    public function __construct(private SqliteDB $inner)
    {
    }

    public function select($prepared_query, $value_array = [], $return_single_layer_array = false, $test = null): mixed
    {
        return $this->inner->select($prepared_query, $value_array, $return_single_layer_array, $test);
    }

    public function insert($prepared_query, $value_array = [], $return_insert_id = false)
    {
        return $this->inner->insert($prepared_query, $value_array, $return_insert_id);
    }

    public function update($prepared_query, $value_array = [])
    {
        return $this->inner->update($prepared_query, $value_array);
    }

    public function delete($prepared_query, $value_array = [])
    {
        if ($this->lie && str_contains((string) $prepared_query, 'FROM chat_messages')) {
            return true;
        }

        return $this->inner->delete($prepared_query, $value_array);
    }

    public function begin_transaction(): bool
    {
        return $this->inner->begin_transaction();
    }

    public function commit(): bool
    {
        return $this->inner->commit();
    }

    public function roll_back(): bool
    {
        return $this->inner->roll_back();
    }
}
