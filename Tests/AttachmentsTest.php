<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Attachments;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Notifier;
use estuaries_modules\Chat\Presenter;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Sealed attachments: what lands on disk is never the file, only a reader
 * of the conversation gets it back, and a refused upload leaves nothing
 * behind. The scratch app_root (ChatHarness) holds the uploads folder.
 */
final class AttachmentsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** A 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** A role only some people hold, so a room can be closed to the rest. */
    private const STAFF = 7;

    protected function setUp(): void
    {
        $this->setUpChat(42, [3, self::STAFF]);
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
    }

    protected function tearDown(): void
    {
        $_FILES = [];
        $this->tearDownChat();
        Settings::forget();
    }


    private function attachments(?\Closure $ini = null): Attachments
    {
        // every scratch file counts as a browser upload here
        return new Attachments($this->core, $this->access(), $this->sealer(), static fn(string $path): bool => is_file($path),
            $this->flood, $ini ?? self::fixedIni());
    }

    private function messagesWith(Attachments $attachments): Messages
    {
        $access = $this->access();

        return new Messages($this->core, $access, $this->sealer(), $this->flood,
            new Notifier($this->core, $access, '/chat', $this->bells), $attachments);
    }

    /** One $_FILES entry over a scratch temp file holding $bytes. */
    private function file(string $name, string $bytes, int $error = UPLOAD_ERR_OK): array
    {
        $tmp = $this->scratch . '/php' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $bytes);

        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => $error, 'size' => strlen($bytes)];
    }

    private function png(): string
    {
        return (string) base64_decode(self::PNG);
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    /** @return list<string> the files in the chat folder, .htaccess aside */
    private function storedFiles(): array
    {
        $dir = $this->scratch . '/assets/uploads/chat';
        if (!is_dir($dir)) {
            return [];
        }

        return array_values(array_filter(scandir($dir) ?: [], static fn(string $f): bool => $f[0] !== '.'));
    }

    private function rowCount(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_attachments', [], true)['n'];
    }

    /* ---------------------------------------------------------- storing */

    public function testTheFileOnDiskIsSealedNeverTheOriginal(): void
    {
        $room  = $this->room();
        $bytes = $this->png();

        $result = $this->attachments()->upload($room, $this->file('buoy photo.png', $bytes));

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('buoy photo.png', $result['name']);
        $this->assertSame('image/png', $result['mime']);
        $this->assertSame(strlen($bytes), $result['size']);

        $row = $this->db->select('SELECT * FROM chat_attachments WHERE chat_attachments_id = :id', ['id' => $result['id']], true);
        $this->assertSame(0, (int) $row['message_id']);
        $this->assertSame(42, (int) $row['user_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row['stored_name']);
        $this->assertStringNotContainsString('buoy', $row['original_name'], 'the original name is sealed');

        $this->assertSame([$row['stored_name']], $this->storedFiles());
        $on_disk = (string) file_get_contents($this->scratch . '/assets/uploads/chat/' . $row['stored_name']);
        $this->assertNotSame($bytes, $on_disk);
        $this->assertStringNotContainsString($bytes, $on_disk);
        $this->assertStringNotContainsString('PNG', $on_disk);
    }

    public function testTheFolderRefusesTheWebAndHoldsTheHtaccess(): void
    {
        $folder = $this->attachments()->folder();

        $this->assertSame($this->scratch . '/assets/uploads/chat', $folder);
        $this->assertDirectoryExists($folder);
        $this->assertStringContainsString('Require all denied', (string) file_get_contents($folder . '/.htaccess'));
    }

    public function testAFileOverTheLimitIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->db->insert(
            "INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES ('chat_max_upload_mb', '1', :now)",
            ['now' => date('Y-m-d H:i:s')]
        );
        Settings::forget();
        $room = $this->room();

        $result = $this->attachments()->upload($room, $this->file('big.pdf', $this->pdf() . str_repeat('x', 1024 * 1024 + 1)));

        $this->assertFalse($result['ok']);
        $this->assertSame('That file is over 1 MB.', $result['message']);
        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->storedFiles());
    }

    public function testPhpTooLargeForTheServerGetsTheSameRefusal(): void
    {
        $room = $this->room();

        $result = $this->attachments()->upload($room, $this->file('big.pdf', '', UPLOAD_ERR_INI_SIZE));

        $this->assertSame('That file is over 10 MB.', $result['message']);
        $this->assertSame(0, $this->rowCount());
    }

    public function testScriptsAndPagesAreRefusedEvenWhenTheSiteAllowsThem(): void
    {
        $this->core->config['upload_allowed_file_types'] = ['png', 'php', 'html', 'svg'];
        $room = $this->room();

        foreach (['notes.php' => '<?php echo 1;', 'page.html' => '<html><script>alert(1)</script></html>', 'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>'] as $name => $bytes) {
            $result = $this->attachments()->upload($room, $this->file($name, $bytes));
            $this->assertFalse($result['ok'], $name);
            $this->assertSame("That kind of file can't be attached.", $result['message'], $name);
        }

        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->storedFiles());
    }

    public function testAnExtensionTheSiteDoesNotAllowIsRefused(): void
    {
        $this->core->config['upload_allowed_file_types'] = ['pdf'];
        $room = $this->room();

        $result = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));

        $this->assertSame("That kind of file can't be attached.", $result['message']);
    }

    public function testAPngThatIsReallyTextIsRefused(): void
    {
        $room = $this->room();

        $result = $this->attachments()->upload($room, $this->file('photo.png', "just some words, not a picture\n"));

        $this->assertFalse($result['ok']);
        $this->assertSame("That file isn't the kind its name says.", $result['message']);
        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->storedFiles());
    }

    public function testACsvThatIsReallyAPageIsRefused(): void
    {
        $this->core->config['upload_allowed_file_types'] = ['csv'];
        $room = $this->room();

        $result = $this->attachments()->upload($room, $this->file('list.csv', "<html><script>alert(1)</script></html>\n"));

        $this->assertSame("That file isn't the kind its name says.", $result['message']);
        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->storedFiles());

        $ok = $this->attachments()->upload($room, $this->file('list.csv', "a,b\n1,2\n"));
        $this->assertTrue($ok['ok'], $ok['message'] ?? '');
    }

    /** Markup and script never agree with any extension; the office types that say "xml" still do. */
    public function testMarkupAndScriptMimesNeverAgree(): void
    {
        $agrees = new \ReflectionMethod(Attachments::class, 'agrees');

        foreach ([
            ['csv', 'text/html'], ['csv', 'text/xml'], ['csv', 'text/javascript'], ['csv', 'text/x-php'],
            ['docx', 'application/xhtml+xml'], ['docx', 'application/xml'], ['docx', 'application/javascript'],
            ['xlsx', 'application/x-httpd-php'], ['zip', 'application/ecmascript'], ['png', 'image/svg+xml'],
            ['txt', 'text/html'],
        ] as [$ext, $mime]) {
            $this->assertFalse($agrees->invoke(null, $ext, $mime), "{$ext} as {$mime}");
        }

        foreach ([
            ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            ['odt', 'application/vnd.oasis.opendocument.text'],
            ['doc', 'application/msword'], ['csv', 'text/csv'], ['csv', 'text/plain'], ['pdf', 'application/pdf'],
        ] as [$ext, $mime]) {
            $this->assertTrue($agrees->invoke(null, $ext, $mime), "{$ext} as {$mime}");
        }
    }

    public function testThe31stFileInTenMinutesIsRefused(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();

        for ($i = 0; $i < Attachments::FLOOD_LIMIT; $i++) {
            $this->assertTrue($attachments->upload($room, $this->file('n' . $i . '.png', $this->png()))['ok'], (string) $i);
        }

        $result = $attachments->upload($room, $this->file('one-more.png', $this->png()));

        $this->assertSame("You're uploading too fast — wait a few minutes.", $result['message']);
        $this->assertSame(Attachments::FLOOD_LIMIT, $this->rowCount());
        $this->assertCount(Attachments::FLOOD_LIMIT, $this->storedFiles());
        $this->assertSame("You're uploading too fast — wait a few minutes.",
            $attachments->store_bytes($room, $this->png(), 'p.png', 'image/png')['message']);

        $this->actAs(43, [3]);
        $this->assertTrue($this->attachments()->upload($room, $this->file('ben.png', $this->png()))['ok'], 'the limit is per person');
    }

    public function testARefusedFileDoesNotCountTowardTheLimit(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();

        for ($i = 0; $i < Attachments::FLOOD_LIMIT + 5; $i++) {
            $attachments->upload($room, $this->file('n.png', "words\n"));
        }

        $this->assertTrue($attachments->upload($room, $this->file('real.png', $this->png()))['ok']);
    }

    public function testStoredBytesMustBeThePictureTheySayTheyAre(): void
    {
        $room = $this->room();

        $this->assertSame("That file isn't the kind its name says.",
            $this->attachments()->store_bytes($room, $this->png(), 'p.gif', 'image/gif')['message']);
        $this->assertSame("That kind of file can't be attached.",
            $this->attachments()->store_bytes($room, "plain words\n", 'p.txt', 'text/plain')['message']);
        $this->assertSame(0, $this->rowCount());

        $ok = $this->attachments()->store_bytes($room, $this->png(), 'p.png', 'image/png');
        $this->assertTrue($ok['ok'], $ok['message'] ?? '');
    }

    public function testPhpShorthandIsReadAsBytes(): void
    {
        $this->assertSame(2 * 1024 * 1024, Attachments::ini_bytes('2M'));
        $this->assertSame(2 * 1024 * 1024, Attachments::ini_bytes('2m'));
        $this->assertSame(1024 * 1024 * 1024, Attachments::ini_bytes('1G'));
        $this->assertSame(512 * 1024, Attachments::ini_bytes('512K'));
        $this->assertSame(1048576, Attachments::ini_bytes('1048576'));
        $this->assertSame(0, Attachments::ini_bytes(''));
        $this->assertSame(0, Attachments::ini_bytes('lots'));
        $this->assertSame(-1, Attachments::ini_bytes('-1'));
    }

    public function testTheLimitIsWhatPhpWillLetArrive(): void
    {
        $ini = static fn(array $values): \Closure => static fn(string $key): string => $values[$key] ?? '';

        $this->assertSame(10, $this->attachments($ini(['upload_max_filesize' => '64M', 'post_max_size' => '64M']))->max_mb());
        $this->assertSame(2, $this->attachments($ini(['upload_max_filesize' => '2M', 'post_max_size' => '8M']))->max_mb());
        $this->assertSame(7, $this->attachments($ini(['upload_max_filesize' => '1G', 'post_max_size' => '8M']))->max_mb());
        $this->assertSame(10, $this->attachments($ini(['upload_max_filesize' => '0', 'post_max_size' => '-1']))->max_mb());
        $this->assertSame(1, $this->attachments($ini(['upload_max_filesize' => '512K', 'post_max_size' => '8M']))->max_mb());

        $small = $this->attachments($ini(['upload_max_filesize' => '2M', 'post_max_size' => '8M']));
        $this->assertSame('That file is over 2 MB.', $small->too_big());
        $result = $small->upload($this->room(), $this->file('big.pdf', $this->pdf() . str_repeat('x', 3 * 1024 * 1024)));
        $this->assertSame('That file is over 2 MB.', $result['message']);
    }

    /** The page's boot number is the effective one: Chat's own Attachments, under php.ini reporting 2M. */
    public function testThePageReportsWhatPhpWillLetArrive(): void
    {
        $property = new \ReflectionProperty(\estuaries_modules\Chat\Chat::class, 'parts');
        $parts    = $property->getValue($this->chat);
        $parts['ini'] = static fn(string $key): string => '2M';
        $property->setValue($this->chat, $parts);

        $html = $this->chat->rout_index([], []);
        preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m);

        $this->assertSame(1, json_decode($m[1], true)['max_upload_mb'], '2M upload, 2M post less 1 MB');
    }

    public function testAStoredNameThatIsNotOursIsNeverOpened(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));
        $this->db->update('UPDATE chat_attachments SET stored_name = :s WHERE chat_attachments_id = :id',
            ['s' => '../../config/secrets.key', 'id' => $up['id']]);

        $this->assertNull($this->attachments()->fetch($up['id']));
        $this->assertSame(404, $this->attachments()->response($up['id'])['status']);
    }

    public function testAFileThatWasNotUploadedIsRefused(): void
    {
        $room        = $this->room();
        $attachments = new Attachments($this->core, $this->access(), $this->sealer(), static fn(string $path): bool => false,
            $this->flood, self::fixedIni());

        $result = $attachments->upload($room, $this->file('buoy.png', $this->png()));

        $this->assertSame("The file didn't arrive — try again.", $result['message']);
        $this->assertSame(0, $this->rowCount());
    }

    public function testICannotUploadWhereICannotPost(): void
    {
        $closed = $this->room('Staff', '900', '');
        $this->actAs(43, [3]);

        $result = $this->attachments()->upload($closed, $this->file('buoy.png', $this->png()));

        $this->assertSame(Access::NOT_THERE, $result['message']);

        $muted = $this->room();
        $this->mute(43);
        $result = $this->attachments()->upload($muted, $this->file('buoy.png', $this->png()));

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $this->rowCount());
    }

    public function testADocumentAndATextFileAreAccepted(): void
    {
        $room = $this->room();

        $pdf = $this->attachments()->upload($room, $this->file('minutes.pdf', $this->pdf()));
        $txt = $this->attachments()->upload($room, $this->file('notes.txt', "the buoy needs a battery\n"));

        $this->assertTrue($pdf['ok'], $pdf['message'] ?? '');
        $this->assertSame('application/pdf', $pdf['mime']);
        $this->assertTrue($txt['ok'], $txt['message'] ?? '');
        $this->assertSame('text/plain', $txt['mime']);
    }

    /* --------------------------------------------------------- reading */

    public function testOnlyAReaderGetsTheFileBack(): void
    {
        $room        = $this->room('Staff', (string) self::STAFF, '');
        $attachments = $this->attachments();
        $up          = $attachments->upload($room, $this->file('buoy.png', $this->png()));
        $this->messagesWith($attachments)->send($room, 'here it is', 0, [$up['id']]);

        [$bytes, $row] = $attachments->fetch($up['id']);
        $this->assertSame($this->png(), $bytes);
        $this->assertSame('buoy.png', $row['name']);

        $this->actAs(44, [3, self::STAFF]);
        $this->assertSame($this->png(), $this->attachments()->fetch($up['id'])[0]);

        $this->actAs(43, [3]);
        $this->assertNull($this->attachments()->fetch($up['id']));
        $this->assertNull($this->attachments()->fetch($up['id'] + 100));
    }

    public function testAnUnsentFileIsMineAlone(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));

        $this->assertNotNull($this->attachments()->fetch($up['id']));

        $this->actAs(43, [3]);
        $this->assertNull($this->attachments()->fetch($up['id']));
    }

    public function testNobodySignedInAndAGuestGetNothing(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));

        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        $this->assertNull($this->attachments()->fetch($up['id']));
        $this->assertSame(404, $this->attachments()->response($up['id'])['status']);

        Guest::start('chat_test', 5, ['label' => 'Visitor']);
        $this->assertNull($this->attachments()->fetch($up['id']));
        $this->assertSame($this->attachments()->response($up['id'] + 100), $this->attachments()->response($up['id']));
    }

    public function testAPictureIsServedInlineWithTheLockedDownHeaders(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));

        $response = $this->attachments()->response($up['id']);

        $this->assertSame(200, $response['status']);
        $this->assertSame($this->png(), $response['body']);
        $this->assertContains('Content-Type: image/png', $response['headers']);
        $this->assertContains('X-Content-Type-Options: nosniff', $response['headers']);
        $this->assertContains("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox", $response['headers']);
        $this->assertContains('Cache-Control: private, no-store', $response['headers']);
        $this->assertContains('Content-Disposition: inline', $response['headers']);
    }

    public function testADocumentIsADownloadUnderItsOwnName(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('Café "minutes".pdf', $this->pdf()));

        $response = $this->attachments()->response($up['id']);

        $this->assertContains('Content-Type: application/pdf', $response['headers']);
        $this->assertContains(
            'Content-Disposition: attachment; filename="Caf_ _minutes_.pdf"; filename*=UTF-8\'\'' . rawurlencode('Café "minutes".pdf'),
            $response['headers']
        );
    }

    public function testANonReaderAndAMissingIdGetTheSame404(): void
    {
        $room = $this->room();
        $up   = $this->attachments()->upload($room, $this->file('buoy.png', $this->png()));

        $this->actAs(43, [3]);
        $theirs  = $this->attachments()->response($up['id']);
        $missing = $this->attachments()->response($up['id'] + 100);

        $this->assertSame(404, $theirs['status']);
        $this->assertSame($missing, $theirs);
        $this->assertStringNotContainsString((string) $this->png(), $theirs['body']);
    }

    /* ---------------------------------------------- sending and deleting */

    public function testSendLinksOnlyMyOwnUnsentFilesInThatConversation(): void
    {
        $room        = $this->room();
        $other_room  = $this->room('Other');
        $attachments = $this->attachments();
        $messages    = $this->messagesWith($attachments);

        $mine         = $attachments->upload($room, $this->file('a.png', $this->png()))['id'];
        $elsewhere    = $attachments->upload($other_room, $this->file('c.png', $this->png()))['id'];
        $already_sent = $attachments->upload($room, $this->file('d.png', $this->png()))['id'];
        $first        = $messages->send($room, 'first', 0, [$already_sent])['id'];

        $this->actAs(43, [3]);
        $theirs = $this->attachments()->upload($room, $this->file('b.png', $this->png()))['id'];
        $this->actAs(42, [3, self::STAFF]);

        $sent = $messages->send($room, 'second', 0, [$mine, $theirs, $elsewhere, $already_sent]);

        $this->assertSame([$mine], array_column($messages->message($sent['id'])['attachments'], 'id'));
        $this->assertSame([$already_sent], array_column($messages->message($first)['attachments'], 'id'));
        $this->assertSame(0, (int) $this->db->select('SELECT message_id FROM chat_attachments WHERE chat_attachments_id = :a', ['a' => $theirs], true)['message_id']);
        $this->assertSame(0, (int) $this->db->select('SELECT message_id FROM chat_attachments WHERE chat_attachments_id = :a', ['a' => $elsewhere], true)['message_id']);
    }

    public function testAFileAloneIsAMessage(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $up          = $attachments->upload($room, $this->file('buoy.png', $this->png()));

        $sent = $this->messagesWith($attachments)->send($room, '', 0, [$up['id']]);

        $this->assertTrue($sent['ok'], $sent['message'] ?? '');
    }

    public function testAPresentedMessageCarriesItsFilesOpened(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $up          = $attachments->upload($room, $this->file('buoy.png', $this->png()));
        $doc         = $attachments->upload($room, $this->file('minutes.pdf', $this->pdf()));
        $messages    = $this->messagesWith($attachments);
        $id          = $messages->send($room, 'two files', 0, [$up['id'], $doc['id']])['id'];

        $this->assertSame([
            ['id' => $up['id'], 'name' => 'buoy.png', 'mime' => 'image/png', 'size' => strlen($this->png()), 'is_image' => true],
            ['id' => $doc['id'], 'name' => 'minutes.pdf', 'mime' => 'application/pdf', 'size' => strlen($this->pdf()), 'is_image' => false],
        ], $messages->message($id)['attachments']);
    }

    public function testAPageOfMessagesReadsItsFilesInOneQuery(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $messages    = $this->messagesWith($attachments);

        $count = function () use ($room, $attachments): int {
            $rows   = $this->db->select('SELECT * FROM chat_messages WHERE conversation_id = :c', ['c' => $room]) ?: [];
            $before = $_SESSION['db_hits'];
            (new Presenter($this->core, $this->sealer(), $this->access(), $attachments))->messages($rows);

            return $_SESSION['db_hits'] - $before;
        };

        $messages->send($room, 'one', 0, [$attachments->upload($room, $this->file('a.png', $this->png()))['id']]);
        $one = $count();

        for ($i = 0; $i < 4; $i++) {
            $messages->send($room, 'more ' . $i, 0, [$attachments->upload($room, $this->file('b.png', $this->png()))['id']]);
        }
        $five = $count();

        $this->assertSame($one, $five);
    }

    public function testDeletingAMessageDeletesItsFiles(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $messages    = $this->messagesWith($attachments);
        $up          = $attachments->upload($room, $this->file('buoy.png', $this->png()));
        $keep        = $attachments->upload($room, $this->file('keep.png', $this->png()));
        $id          = $messages->send($room, 'gone soon', 0, [$up['id']])['id'];
        $this->assertCount(2, $this->storedFiles());

        $this->assertTrue($messages->delete($id)['ok']);

        $this->assertSame(1, $this->rowCount());
        $this->assertCount(1, $this->storedFiles());
        $this->assertNull($attachments->fetch($up['id']));
        $this->assertNotNull($attachments->fetch($keep['id']));
        $this->assertSame([], $messages->message($id)['attachments']);
    }

    public function testDeleteForMessageRemovesTheFilesAndRows(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $up          = $attachments->upload($room, $this->file('buoy.png', $this->png()));
        $id          = $this->messagesWith($attachments)->send($room, 'x', 0, [$up['id']])['id'];

        $attachments->delete_for_message($id);

        $this->assertSame(0, $this->rowCount());
        $this->assertSame([], $this->storedFiles());
    }

    public function testOldUnsentFilesAreCleanedUp(): void
    {
        $room        = $this->room();
        $attachments = $this->attachments();
        $old         = $attachments->upload($room, $this->file('old.png', $this->png()));
        $fresh       = $attachments->upload($room, $this->file('fresh.png', $this->png()));
        $sent        = $attachments->upload($room, $this->file('sent.png', $this->png()));
        $this->messagesWith($attachments)->send($room, 'x', 0, [$sent['id']]);
        $this->db->update(
            'UPDATE chat_attachments SET created_at = :t WHERE chat_attachments_id IN (:a, :b)',
            ['t' => date('Y-m-d H:i:s', time() - 7200), 'a' => $old['id'], 'b' => $sent['id']]
        );

        $this->assertSame(1, $attachments->delete_unsent_older_than(3600));

        $this->assertNull($attachments->fetch($old['id']));
        $this->assertNotNull($attachments->fetch($fresh['id']));
        $this->assertNotNull($attachments->fetch($sent['id']));
        $this->assertCount(2, $this->storedFiles());
    }

    /* -------------------------------------------------------- endpoint */

    public function testTheUploadHandlerTakesTheFilesEntry(): void
    {
        $room = $this->room();
        $this->wireAttachments();
        $_FILES = ['file' => $this->file('buoy.png', $this->png())];

        $out = json_decode((string) $this->chat->ajax_upload([], ['conversation_id' => $room]), true);

        $this->assertTrue($out['ok'], $out['message'] ?? '');
        $this->assertSame(['id', 'name', 'mime', 'size', 'is_image'], array_keys($out['attachment']));
        $this->assertSame('buoy.png', $out['attachment']['name']);
        $this->assertTrue($out['attachment']['is_image']);
    }

    public function testTheUploadHandlerWithNoFileSaysSo(): void
    {
        $room = $this->room();
        $this->wireAttachments();
        $_FILES = [];

        $out = json_decode((string) $this->chat->ajax_upload([], ['conversation_id' => $room]), true);

        $this->assertFalse($out['ok']);
        $this->assertSame('Choose a file to attach.', $out['message']);
        $this->assertSame(400, $this->chat->response_status);
    }

    public function testTheUploadHandlerRefusesAConversationICannotRead(): void
    {
        $closed = $this->room('Staff', '900', '');
        $this->actAs(43, [3]);
        $this->wireAttachments();
        $_FILES = ['file' => $this->file('buoy.png', $this->png())];

        $out = json_decode((string) $this->chat->ajax_upload([], ['conversation_id' => $closed]), true);

        $this->assertSame(Access::NOT_THERE, $out['message']);
        $this->assertSame(403, $this->chat->response_status);
    }

    public function testThePageHandsTheClientTheFileLink(): void
    {
        $this->chat->links['file'] = '/chat/m~/file';

        $html = $this->chat->rout_index([], []);
        preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m);
        $boot = json_decode($m[1], true);

        $this->assertSame('/chat/m~/file', $boot['links']['file']);
    }

    /** The orchestrator's Attachments, with scratch files counted as uploads. */
    private function wireAttachments(): void
    {
        $property = new \ReflectionProperty(\estuaries_modules\Chat\Chat::class, 'parts');
        $parts    = $property->getValue($this->chat);
        $parts['attachments'] = new Attachments($this->core, new Access($this->core, $this->chat->module_config['roles']),
            $this->sealer(), static fn(string $path): bool => is_file($path), $this->flood, self::fixedIni());
        $property->setValue($this->chat, $parts);
    }
}
