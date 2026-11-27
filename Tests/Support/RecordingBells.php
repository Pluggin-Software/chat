<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use estuaries\CoreNotifications;
use ReflectionClass;

/**
 * A CoreNotifications that records the two calls Chat makes instead of
 * writing them (the real add_notification() writes MySQL's `VALUE(...)`,
 * which SQLite refuses, and its constructor builds a User).
 */
final class RecordingBells extends CoreNotifications
{
    /** @var list<array{author:int, title:string, content:string, to:array, link:?string, link_text:?string, token:?string}> */
    public array $added = [];

    /** @var list<?string> tokens passed to mark_notifications_read() */
    public array $read_tokens = [];

    public static function make(): self
    {
        return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function add_notification($author_user_id, $title, $content, array $to_user_ids, $link = null, $link_text = null, $token = null)
    {
        $this->added[] = [
            'author'    => (int) $author_user_id,
            'title'     => (string) $title,
            'content'   => (string) $content,
            'to'        => $to_user_ids,
            'link'      => $link,
            'link_text' => $link_text,
            'token'     => $token,
        ];
        $this->calls[] = 'add:' . $token;

        return count($this->added);
    }

    public function mark_notifications_read($CoreNotifications_lu_id = null, $token = null): bool
    {
        $this->read_tokens[] = $token;

        return true;
    }

    /** @var list<?string> tokens passed to delete_notification(), in call order with adds */
    public array $deleted_tokens = [];

    /** @var list<string> 'delete:{token}' / 'add:{token}', to check a replace happens before its add */
    public array $calls = [];

    public function delete_notification($CoreNotifications_lu_id = null, $token = null)
    {
        $this->deleted_tokens[] = $token;
        $this->calls[] = 'delete:' . $token;

        return true;
    }

    /** @return list<int> everyone told, in order */
    public function recipients(): array
    {
        $ids = [];
        foreach ($this->added as $call) {
            foreach ($call['to'] as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}
