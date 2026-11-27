<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use DateTimeImmutable;
use DateTimeZone;
use estuaries\Export;
use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\Exports;
use estuaries_modules\Chat\Presenter;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Tests\Support\SourceOf;

/**
 * Exports (Task 16): a room (its moderators), a conversation I can read
 * (personal), and the Records Officer's export of any conversation, with a
 * reason, logged before the file is built, and "tell participants". Only a
 * Super User grants the officer, and no role implies it — a Super User or
 * Admin who is not one is refused like anyone else.
 */
final class ExportsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    private const ADMIN   = 900;
    private const OFFICER = 50;
    private const SUPER   = 60;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cy', 'Young');
        $this->user(self::OFFICER, 'Rhea', 'Cord');
        $this->user(self::SUPER, 'Sam', 'Super');
        $this->anyoneMayDm();
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    /* ------------------------------------------------------------ helpers */

    private function exports(): Exports
    {
        return new Exports($this->core, $this->access(), $this->sealer(), $this->bells);
    }

    private function makeOfficer(int $user_id): void
    {
        $this->db->insert(
            'INSERT INTO chat_records_officers (user_id, granted_by, granted_at) VALUES (:u, 1, :now)',
            ['u' => $user_id, 'now' => date('Y-m-d H:i:s')]
        );
    }

    /** A DM between 42 and 43 with one message from each; I end as 42. */
    private function dm(): int
    {
        $this->actAs(42, [3]);
        $id = (int) $this->conversations()->start_direct([43])['id'];
        $this->messages()->send($id, 'hello Ben');
        $this->actAs(43, [3]);
        $this->messages()->send($id, 'hi Ada');
        $this->actAs(42, [3]);
        // the sends' own bells, so a test sees only what the export rang
        $this->bells->added = [];

        return $id;
    }

    private function send(int $conversation_id, string $body, int $parent_id = 0): int
    {
        $r = $this->messages()->send($conversation_id, $body, $parent_id);
        $this->assertTrue($r['ok'], (string) ($r['message'] ?? ''));

        return (int) $r['id'];
    }

    private function logCount(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_export_log', [], true)['n'];
    }

    /** @return list<list<string>> the CSV's rows, the BOM checked and stripped */
    private function csvRows(string $bytes): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes);
        $h = fopen('php://temp', 'r+');
        fwrite($h, substr($bytes, 3));
        rewind($h);
        $rows = [];
        while (($row = fgetcsv($h, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($h);

        return $rows;
    }

    /** A stored server time for a wall-clock moment in the site's timezone. */
    private static function storedAt(string $site_local): string
    {
        return (new DateTimeImmutable($site_local, new DateTimeZone('America/New_York')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');
    }

    /* ---------------------------------------------------- records officer */

    public function testASuperUserWhoIsNotAnOfficerIsRefusedARecordsExport(): void
    {
        $dm = $this->dm();
        $this->actAs(self::SUPER, [1]);

        $r = $this->exports()->records($dm, null, null, 'csv', 'A records request', true);

        $this->assertFalse($r['ok']);
        $this->assertSame(Exports::NOT_OFFICER, $r['message']);
        $this->assertSame(0, $this->logCount());
        $this->assertSame([], $this->bells->added);
    }

    public function testAnAdminOrChatAdminIsNotAnOfficerEither(): void
    {
        $dm = $this->dm();
        foreach ([[2], [3, self::ADMIN]] as $roles) {
            $this->actAs(44, $roles);
            $this->assertFalse($this->exports()->is_officer(44));
            $this->assertFalse($this->exports()->records($dm, null, null, 'csv', 'why', false)['ok']);
        }
        $this->assertSame(0, $this->logCount());
    }

    public function testAnOfficerExportsADirectMessageTheyAreNotIn(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        $r = $this->exports()->records($dm, null, null, 'csv', 'Public records request 12', false);

        $this->assertTrue($r['ok'], (string) ($r['message'] ?? ''));
        $this->assertSame('text/csv; charset=UTF-8', $r['mime']);
        $this->assertStringEndsWith('.csv', $r['filename']);
        $rows = $this->csvRows($r['bytes']);
        $this->assertSame(Exports::CSV_HEADER, $rows[0]);
        $this->assertSame(['Ada Lovelace', 'hello Ben'], [$rows[1][1], $rows[1][2]]);
        $this->assertSame(['Ben Franklin', 'hi Ada'], [$rows[2][1], $rows[2][2]]);

        $log = $this->db->select('SELECT * FROM chat_export_log', [], true);
        $this->assertSame(self::OFFICER, (int) $log['actor']);
        $this->assertSame('records', $log['kind']);
        $this->assertSame($dm, (int) $log['conversation_id']);
        $this->assertSame('csv', $log['format']);
        $this->assertSame('Public records request 12', $log['reason']);
        $this->assertSame(0, (int) $log['notified']);
    }

    public function testARecordsExportNeedsAReasonOfAtMost500Characters(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        foreach (['', '   ', str_repeat('x', Exports::REASON_MAX + 1)] as $reason) {
            $r = $this->exports()->records($dm, null, null, 'csv', $reason, true);
            $this->assertFalse($r['ok']);
        }
        $this->assertSame(0, $this->logCount());
        $this->assertSame([], $this->bells->added);

        $this->assertTrue($this->exports()->records($dm, null, null, 'csv', str_repeat('x', Exports::REASON_MAX), false)['ok']);
    }

    public function testTheLogRowIsWrittenBeforeTheFileEvenForAnEmptyConversation(): void
    {
        $this->actAs(42, [3]);
        $empty = (int) $this->conversations()->start_direct([44])['id'];
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        $r = $this->exports()->records($empty, null, null, 'csv', 'Audit', false);

        $this->assertTrue($r['ok']);
        $this->assertSame(1, $this->logCount());
        $this->assertSame([Exports::CSV_HEADER], $this->csvRows($r['bytes']));
    }

    public function testAMissingLogRowRefusesTheExport(): void
    {
        $dm = $this->dm();
        $this->db->exec('DROP TABLE chat_export_log');

        $r = $this->exports()->personal($dm, null, null, 'csv');

        $this->assertFalse($r['ok']);
        $this->assertSame(Exports::NOT_LOGGED, $r['message']);
        $this->assertArrayNotHasKey('bytes', $r);
    }

    public function testAMessageThatWillNotOpenExportsTheFixedText(): void
    {
        $dm = $this->dm();
        $this->db->insert(
            "INSERT INTO chat_messages (conversation_id, parent_id, user_id, body, created_at, changed_at)
             VALUES (:c, 0, 43, :body, :now, :now)",
            // sealed with some other server's key
            ['c' => $dm, 'body' => \estuaries\Secrets::encrypt_with('hello', sodium_crypto_secretbox_keygen()), 'now' => date('Y-m-d H:i:s')]
        );

        $r = $this->exports()->personal($dm, null, null, 'csv');

        $this->assertTrue($r['ok']);
        $this->assertSame(Presenter::UNREADABLE, $this->csvRows($r['bytes'])[3][2]);
    }

    public function testTellingParticipantsSendsExactlyOneBellEach(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        $this->assertTrue($this->exports()->records($dm, null, null, 'csv', 'Audit', true)['ok']);

        $to = $this->bells->recipients();
        sort($to);
        $this->assertSame([42, 43], $to);
        $this->assertCount(2, $this->bells->added);
        foreach ($this->bells->added as $bell) {
            $this->assertSame(Exports::NOTICE_TITLE, $bell['title']);
            $this->assertStringContainsString('by the records officer', $bell['content']);
            $this->assertStringContainsString('Direct message', $bell['content']);
            $this->assertSame('chat_c' . $dm . '_u' . $bell['to'][0], $bell['token']);
        }
        $this->assertSame(1, (int) $this->db->select('SELECT notified FROM chat_export_log', [], true)['notified']);
    }

    public function testUntickedTellsNobody(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        $this->assertTrue($this->exports()->records($dm, null, null, 'csv', 'Audit', false)['ok']);

        $this->assertSame([], $this->bells->added);
    }

    public function testAnOfficerCanFindAnyConversationByMemberName(): void
    {
        $dm = $this->dm();
        $room = $this->room('Field Notes');
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);

        $found = $this->exports()->find_conversations('Franklin');
        $this->assertSame([['id' => $dm, 'kind' => 'dm', 'label' => 'Direct message: Ada Lovelace and Ben Franklin']], $found);

        $this->assertSame($room, $this->exports()->find_conversations('field')[0]['id']);
        $this->assertSame([], $this->exports()->find_conversations('nobody-matches'));

        // a Super User who is not an officer finds nothing
        $this->actAs(self::SUPER, [1]);
        $this->assertSame([], $this->exports()->find_conversations('Franklin'));
    }

    /* ------------------------------------------------- room and personal */

    public function testPersonalIsRefusedForAConversationILeft(): void
    {
        $this->actAs(42, [3]);
        $group = (int) $this->conversations()->start_direct([43, 44])['id'];
        $this->send($group, 'before I go');
        $this->conversations()->leave($group);

        $r = $this->exports()->personal($group, null, null, 'csv');

        $this->assertFalse($r['ok']);
        $this->assertSame(Access::NOT_THERE, $r['message']);
        $this->assertSame(0, $this->logCount());
    }

    public function testPersonalExportsAConversationIAmInAndLogsIt(): void
    {
        $dm = $this->dm();

        $r = $this->exports()->personal($dm, null, null, 'csv');

        $this->assertTrue($r['ok']);
        $this->assertCount(3, $this->csvRows($r['bytes']));
        $log = $this->db->select('SELECT * FROM chat_export_log', [], true);
        $this->assertSame(['personal', 42, ''], [$log['kind'], (int) $log['actor'], $log['reason']]);
    }

    public function testARoomExportIsForTheRoomsModerators(): void
    {
        $room = $this->room('General');
        $this->actAs(43, [3]);
        $this->send($room, 'morning');

        // a reader who does not moderate
        $this->assertFalse($this->exports()->room($room, null, null, 'csv')['ok']);
        // a dm is not a room
        $dm = $this->dm();
        $this->actAs(42, [3, self::ADMIN]);
        $this->assertFalse($this->exports()->room($dm, null, null, 'csv')['ok']);
        $this->assertSame(0, $this->logCount());

        $r = $this->exports()->room($room, null, null, 'csv');
        $this->assertTrue($r['ok']);
        $this->assertSame('morning', $this->csvRows($r['bytes'])[1][2]);
        $this->assertSame('room', $this->db->select('SELECT kind FROM chat_export_log', [], true)['kind']);
    }

    /* ----------------------------------------------------------- the file */

    public function testCellsThatLookLikeFormulasArePrefixed(): void
    {
        $this->user(45, '=Evil', 'Name');
        $this->actAs(45, [3]);
        $room = $this->room();
        foreach (['=HYPERLINK("http://x")', '+1', '-2', '@SUM(A1)', 'plain'] as $body) {
            $this->send($room, $body);
        }
        $this->actAs(42, [3, self::ADMIN]);

        $rows = $this->csvRows($this->exports()->room($room, null, null, 'csv')['bytes']);

        $this->assertSame(["'=HYPERLINK(\"http://x\")", "'+1", "'-2", "'@SUM(A1)", 'plain'], array_column(array_slice($rows, 1), 2));
        $this->assertSame("'=Evil Name", $rows[1][1]);
    }

    public function testRepliesNameTheirThreadAttachmentsAreNamedAndDeletedMessagesAreLeftOut(): void
    {
        $room   = $this->room();
        $parent = $this->send($room, 'question');
        $this->actAs(43, [3]);
        $reply  = $this->send($room, 'answer', $parent);
        $gone   = $this->send($room, 'oops');
        $this->messages()->delete($gone);
        $this->db->insert(
            "INSERT INTO chat_attachments (message_id, conversation_id, user_id, stored_name, original_name, mime, size, created_at)
             VALUES (:m, :c, 43, 'x', :name, 'application/pdf', 10, :now)",
            ['m' => $reply, 'c' => $room, 'name' => $this->sealer()->seal('minutes.pdf'), 'now' => date('Y-m-d H:i:s')]
        );

        $rows = $this->csvRows($this->exports()->personal($room, null, null, 'csv')['bytes']);

        $this->assertCount(3, $rows);
        $this->assertSame(['question', ''], [$rows[1][2], $rows[1][3]]);
        $this->assertSame('answer', $rows[2][2]);
        $this->assertSame($rows[1][0] . ', Ada Lovelace', $rows[2][3]);
        $this->assertSame('minutes.pdf', $rows[2][4]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $rows[1][0]);
    }

    public function testTheDateRangeIsInclusiveInTheSiteTimezone(): void
    {
        $room = $this->room();
        $ids  = [];
        foreach (['before', 'first', 'last', 'after'] as $body) {
            $ids[$body] = $this->send($room, $body);
        }
        $day  = (new DateTimeImmutable('@' . (time() - 10 * 86400)))->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d');
        $prev = (new DateTimeImmutable($day . ' 12:00', new DateTimeZone('America/New_York')))->modify('-1 day')->format('Y-m-d');
        $next = (new DateTimeImmutable($day . ' 12:00', new DateTimeZone('America/New_York')))->modify('+1 day')->format('Y-m-d');
        $times = [
            'before' => $prev . ' 23:59:30',
            'first'  => $day . ' 00:00:10',
            'last'   => $day . ' 23:59:50',
            'after'  => $next . ' 00:00:05',
        ];
        foreach ($times as $body => $local) {
            $this->db->update('UPDATE chat_messages SET created_at = :t WHERE chat_messages_id = :id', ['t' => self::storedAt($local), 'id' => $ids[$body]]);
        }

        $rows = $this->csvRows($this->exports()->personal($room, $day, $day, 'csv')['bytes']);
        $this->assertSame(['first', 'last'], array_column(array_slice($rows, 1), 2));

        $rows = $this->csvRows($this->exports()->personal($room, $day, null, 'csv')['bytes']);
        $this->assertSame(['first', 'last', 'after'], array_column(array_slice($rows, 1), 2));

        $log = $this->db->select('SELECT date_from, date_to FROM chat_export_log ORDER BY chat_export_log_id LIMIT 1', [], true);
        $this->assertSame([$day, $day], [$log['date_from'], $log['date_to']]);
    }

    public function testBadDatesAndFormatsAreRefusedBeforeAnythingIsLogged(): void
    {
        $dm = $this->dm();
        $today = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')));
        $later = $today->modify('+2 days')->format('Y-m-d');
        $soon  = $today->modify('+1 day')->format('Y-m-d');

        foreach ([['not-a-date', null, 'csv'], [null, '2026-02-30', 'csv'], [$later, $soon, 'csv'], [null, null, 'xls']] as [$from, $to, $format]) {
            $this->assertFalse($this->exports()->personal($dm, $from, $to, $format)['ok'], (string) json_encode([$from, $to, $format]));
        }
        $this->assertSame(0, $this->logCount());
    }

    public function testAPdfExportIsAPdf(): void
    {
        $dm = $this->dm();
        $this->send($dm, '<b>not markup</b> & more');

        $r = $this->exports()->personal($dm, null, null, 'pdf');

        $this->assertTrue($r['ok']);
        $this->assertSame(Export::PDF_MIME, $r['mime']);
        $this->assertStringStartsWith('%PDF', $r['bytes']);
        $this->assertStringEndsWith('.pdf', $r['filename']);
        $html = Exports::pdf_rows([[
            'when' => 'Nov 1, 9:00 am', 'from' => '<i>Ada</i>', 'message' => "<b>not markup</b> & more\nline two",
            'thread_of' => 'Ben <script>', 'attachments' => ['a<b>.pdf'],
        ]]);
        $this->assertStringContainsString('&lt;b&gt;not markup&lt;/b&gt; &amp; more<br>', $html);
        $this->assertStringNotContainsString('<b>not', $html);
        $this->assertStringNotContainsString('<i>Ada', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('a&lt;b&gt;.pdf', $html);
    }

    /* ------------------------------------------------------------ officers */

    public function testOnlyASuperUserGrantsAndRevokesTheOfficer(): void
    {
        $this->actAs(42, [2, self::ADMIN]);
        $this->assertFalse($this->exports()->grant_officer(self::OFFICER)['ok']);
        $this->assertFalse($this->exports()->is_officer(self::OFFICER));

        $this->actAs(self::SUPER, [1]);
        $this->assertTrue($this->exports()->grant_officer(self::OFFICER)['ok']);
        $this->assertTrue($this->exports()->grant_officer(self::OFFICER)['ok'], 'granting twice is fine');
        $this->assertTrue($this->exports()->is_officer(self::OFFICER));
        $this->assertFalse($this->exports()->grant_officer(999)['ok'], 'no such account');

        $this->actAs(42, [2, self::ADMIN]);
        $this->assertFalse($this->exports()->revoke_officer(self::OFFICER)['ok']);
        $this->assertTrue($this->exports()->is_officer(self::OFFICER));

        $this->actAs(self::SUPER, [1]);
        $this->assertTrue($this->exports()->revoke_officer(self::OFFICER)['ok']);
        $this->assertFalse($this->exports()->is_officer(self::OFFICER));
    }

    public function testARevokeKeepsTheStintAndAGrantStartsANewOne(): void
    {
        $this->actAs(self::SUPER, [1]);
        $this->assertTrue($this->exports()->grant_officer(self::OFFICER)['ok']);
        $this->assertTrue($this->exports()->revoke_officer(self::OFFICER)['ok']);

        $row = $this->db->select('SELECT * FROM chat_records_officers WHERE user_id = :u', ['u' => self::OFFICER], true);
        $this->assertSame(self::SUPER, (int) $row['revoked_by']);
        $this->assertNotNull($row['revoked_at']);
        $this->assertFalse($this->exports()->is_officer(self::OFFICER));
        $this->assertSame([], $this->exports()->officers());
        $past = $this->exports()->officers(true);
        $this->assertSame(['Rhea Cord', 'Sam Super'], [$past[0]['name'], $past[0]['revoked_by']]);
        $this->assertArrayHasKey(self::OFFICER, $this->exports()->officer_candidates(), 'a past officer can be granted again');

        // a revoked officer is refused like anyone else
        $dm = $this->dm();
        $this->actAs(self::OFFICER, [3]);
        $this->assertSame(Exports::NOT_OFFICER, $this->exports()->records($dm, null, null, 'csv', 'audit', false)['message']);

        $this->user(61, 'Sue', 'Second');
        $this->actAs(61, [1]);
        $this->assertTrue($this->exports()->grant_officer(self::OFFICER)['ok']);
        $this->assertTrue($this->exports()->grant_officer(self::OFFICER)['ok'], 'granting an officer now changes nothing');
        $rows = $this->db->select(
            'SELECT * FROM chat_records_officers WHERE user_id = :u ORDER BY chat_records_officers_id',
            ['u' => self::OFFICER]
        );
        $this->assertCount(2, $rows, 'the first stint is kept; the grant is a second row');
        $this->assertSame([self::SUPER, self::SUPER], [(int) $rows[0]['granted_by'], (int) $rows[0]['revoked_by']]);
        $this->assertSame([61, null, null], [(int) $rows[1]['granted_by'], $rows[1]['revoked_at'], $rows[1]['revoked_by']]);
        $this->assertTrue($this->exports()->is_officer(self::OFFICER));
        $this->assertCount(1, $this->exports()->officers());
        $this->assertCount(1, $this->exports()->officers(true), 'the first stint is still on the record');

        // a second revoke closes only the open stint; both now show as past
        $this->assertTrue($this->exports()->revoke_officer(self::OFFICER)['ok']);
        $this->assertFalse($this->exports()->is_officer(self::OFFICER));
        $past = $this->exports()->officers(true);
        $this->assertCount(2, $past);
        $this->assertSame(['Sue Second', 'Sam Super'], [$past[0]['revoked_by'], $past[1]['revoked_by']]);
    }

    public function testParticipantsAreToldOnlyOnceTheFileIsBuilt(): void
    {
        $dm = $this->dm();
        $this->makeOfficer(self::OFFICER);
        $this->actAs(self::OFFICER, [3]);
        // the messages can't be read, so the file can't be built
        $this->db->exec('ALTER TABLE chat_messages RENAME TO chat_messages_away');

        $r = $this->exports()->records($dm, null, null, 'csv', 'Audit', true);

        $this->assertFalse($r['ok']);
        $this->assertSame(Exports::NOT_BUILT, $r['message']);
        $this->assertSame(1, $this->logCount(), 'the log row still came first');
        $this->assertSame([], $this->bells->added);
    }

    public function testTheLogIsForSuperUsersOnly(): void
    {
        $dm = $this->dm();
        $this->assertTrue($this->exports()->personal($dm, null, null, 'csv')['ok']);

        $this->actAs(42, [2, self::ADMIN]);
        $this->assertSame([], $this->exports()->log()['rows']);

        $this->actAs(self::SUPER, [1]);
        $rows = $this->exports()->log()['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('Ada Lovelace', $rows[0]['actor_name']);
        $this->assertSame('Direct message: Ada Lovelace and Ben Franklin', $rows[0]['conversation']);
    }

    /* ---------------------------------------------------------- the rules */

    public function testEveryFputcsvPassesEscape(): void
    {
        $source = SourceOf::class_text(Exports::class);
        $this->assertGreaterThan(0, preg_match_all('/fputcsv\(/', $source, $all));
        $this->assertSame(count($all[0]), preg_match_all('/fputcsv\([^;]*escape:\s*\'\'/', $source));
    }

    /**
     * chat_export_log is append only, by construction: outside the tests,
     * the name appears in Exports.php, in config.php's db_tables and in its
     * own install script, and nowhere else (updates.php and every other
     * class, comments included); and in Exports.php every string that
     * names it is a whole INSERT INTO it or a SELECT. Every file is read,
     * not just the classes, so a trait, updates.php or a script cannot
     * slip past. Task 17 adds a behavioral retention test on top.
     */
    public function testOnlyExportsInsertsOrSelectsTheLog(): void
    {
        $root    = Paths::module('Chat');
        $allowed = ['Exports.php', 'config.php', 'assets/install/chat_export_log.sql'];
        $seen    = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr((string) $file->getPathname(), strlen($root) + 1);
            if (str_starts_with($relative, 'Tests/') || str_starts_with($relative, '.git/')
                || !in_array($file->getExtension(), ['php', 'sql', 'twig', 'js'], true)) {
                continue;
            }
            $seen[] = $relative;
            if (preg_match('/chat_export_log/', (string) file_get_contents($file->getPathname())) === 1) {
                $this->assertContains($relative, $allowed, "{$relative} names chat_export_log");
            }
        }
        $this->assertContains('updates.php', $seen);
        $this->assertContains('Concerns/ManageScreens.php', $seen);

        $statements = 0;
        foreach (token_get_all((string) file_get_contents($root . '/Exports.php')) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                || preg_match('/\bchat_export_log\b/', $token[1]) !== 1) {
                continue;
            }
            $statements++;
            $sql = trim($token[1], " \t\n\r'\"");
            $this->assertMatchesRegularExpression('/^(INSERT\s+INTO\s+chat_export_log\b|SELECT\b)/i', $sql, $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(UPDATE|DELETE|TRUNCATE|DROP|ALTER|REPLACE|RENAME)\b/i', $sql, $sql);
        }
        $this->assertSame(3, $statements, 'the one INSERT and the log\'s two SELECTs');
    }
}
