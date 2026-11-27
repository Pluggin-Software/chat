<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests\Support;

use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\ChatSearch;
use estuaries_modules\Chat\Conversations;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Moderation;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Reactions;
use estuaries_modules\Chat\Sealer;
use Tests\Support\MemoryFlood;

/**
 * Builds Chat's working parts over ChatHarness, each wired to the same
 * recording bells and in-memory flood counter so a test can ask who was
 * told and how many sends were counted. Use with ChatHarness.
 */
trait ChatParts
{
    protected RecordingBells $bells;
    protected MemoryFlood $flood;

    protected function setUpParts(): void
    {
        $this->bells = RecordingBells::make();
        $this->flood = new MemoryFlood();
    }

    /**
     * Hands Chat (the orchestrator) the same recording bells and in-memory
     * flood counter, so its handlers never reach a real CoreNotifications,
     * and fixed PHP upload limits (64M each, well above Chat's 10 MB
     * default), so what the page reports never depends on this machine's
     * php.ini.
     */
    protected function wireChat(): void
    {
        (new \ReflectionProperty(\estuaries_modules\Chat\Chat::class, 'parts'))
            ->setValue($this->chat, ['bells' => $this->bells, 'flood' => $this->flood, 'ini' => self::fixedIni()]);
    }

    /** php.ini as Chat's tests see it: upload_max_filesize and post_max_size both 64M. */
    protected static function fixedIni(): \Closure
    {
        return static fn(string $key): string => '64M';
    }

    protected function access(): Access
    {
        return new Access($this->core, $this->chat->module_config['roles']);
    }

    protected function sealer(): Sealer
    {
        return new Sealer($this->scratch);
    }

    protected function conversations(): Conversations
    {
        return new Conversations($this->core, $this->access(), $this->bells);
    }

    protected function notifier(): Notifier
    {
        return new Notifier($this->core, $this->access(), '/chat', $this->bells);
    }

    protected function moderation(): Moderation
    {
        return new Moderation($this->core, $this->access(), '/chat', $this->bells, $this->messages(), $this->flood, $this->sealer());
    }

    protected function reactions(): Reactions
    {
        return new Reactions($this->core, $this->access());
    }

    protected function search(): ChatSearch
    {
        return new ChatSearch($this->core, $this->access(), $this->sealer());
    }

    protected function messages(): Messages
    {
        $access = $this->access();

        return new Messages($this->core, $access, $this->sealer(), $this->flood,
            new Notifier($this->core, $access, '/chat', $this->bells));
    }

    /** An open room (anyone signed in reads and posts), created straight in the table. */
    protected function room(string $name = 'General', string $read_roles = '', string $post_roles = ''): int
    {
        $this->db->insert(
            "INSERT INTO chat_conversations (kind, name, slug, topic, read_roles, post_roles, created_by, created_at)
             VALUES ('room', :name, :slug, '', :r, :p, 1, :now)",
            ['name' => $name, 'slug' => strtolower($name) . '-' . bin2hex(random_bytes(3)),
             'r' => $read_roles, 'p' => $post_roles, 'now' => date('Y-m-d H:i:s')]
        );

        return (int) $this->db->pdo->lastInsertId();
    }

    protected function mute(int $user_id): void
    {
        $this->db->insert(
            'INSERT INTO chat_mutes (user_id, muted_by, until, reason, created_at) VALUES (:u, 1, NULL, \'\', :now)',
            ['u' => $user_id, 'now' => date('Y-m-d H:i:s')]
        );
    }

    protected function block(int $user_id, int $blocked_user_id): void
    {
        $this->db->insert(
            'INSERT INTO chat_blocks (user_id, blocked_user_id, created_at) VALUES (:u, :b, :now)',
            ['u' => $user_id, 'b' => $blocked_user_id, 'now' => date('Y-m-d H:i:s')]
        );
    }

    protected function anyoneMayDm(): void
    {
        $this->db->insert(
            "INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES ('chat_dm_rule', 'anyone', :now)",
            ['now' => date('Y-m-d H:i:s')]
        );
        \estuaries\Settings::forget();
    }
}
