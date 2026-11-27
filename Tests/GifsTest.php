<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Guest;
use estuaries\Integrations;
use estuaries\Secrets;
use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Attachments;
use estuaries_modules\Chat\Chat;
use estuaries_modules\Chat\GifProvider;
use estuaries_modules\Chat\Gifs;
use estuaries_modules\Chat\GiphyProvider;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use estuaries_modules\Chat\Tests\Support\FakeGifProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;

/**
 * GIF search through GIPHY, proxied by the server: the browser is only ever
 * handed Chat's own addresses, a picked GIF is fetched on the server and
 * stored as a sealed attachment, and nothing here touches the network (a
 * FakeGifProvider, or a fake transport under the real GiphyProvider).
 */
final class GifsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    /** A 1x1 GIF. */
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private const PREVIEW = 'https://media1.giphy.com/media/abc123/100w.gif?cid=x&rid=100w.gif&ct=g';
    private const FULL    = 'https://media1.giphy.com/media/abc123/giphy-downsized.gif?cid=x&rid=giphy-downsized.gif&ct=g';

    private FakeGifProvider $provider;

    /** The time Gifs believes it is (its clock seam), moved by a test to age a token. */
    private int $now;

    protected function setUp(): void
    {
        $this->setUpChat(42, [3]);
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');

        $this->now      = time();
        $this->provider = new FakeGifProvider();
        $this->provider->results = [[
            'id' => 'abc123', 'title' => 'Happy Dance GIF', 'preview_url' => self::PREVIEW,
            'full_url' => self::FULL, 'width' => 100, 'height' => 80,
        ]];
        $this->provider->bytes = [self::PREVIEW => $this->gif(), self::FULL => $this->gif()];

        $this->chat->links['gif_preview'] = '/chat/m~/gif/preview';
        $parts = (new \ReflectionProperty(Chat::class, 'parts'))->getValue($this->chat);
        $parts['gif_provider'] = $this->provider;
        $parts['gif_clock']    = fn(): int => $this->now;
        (new \ReflectionProperty(Chat::class, 'parts'))->setValue($this->chat, $parts);
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    /* ------------------------------------------------------------ switch */

    public function testOffByDefaultEverythingRefuses(): void
    {
        $this->saveKey();
        $room = $this->room();

        $this->assertFalse($this->gifs()->enabled());
        $this->assertFalse($this->boot()['gifs_on']);

        $out = json_decode($this->chat->ajax_gif_search([], ['q' => 'happy']), true);
        $this->assertSame(['ok' => false, 'message' => Gifs::OFF], $out);
        $this->assertSame(403, $this->chat->response_status);

        $token = $this->gifs()->sign(self::FULL, Gifs::FULL);
        $out   = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $token, 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Gifs::OFF], $out);
        $this->assertSame(403, $this->chat->response_status);

        $this->assertSame(404, $this->gifs()->preview((string) $this->gifs()->sign(self::PREVIEW, Gifs::PREVIEW))['status']);
        $this->assertSame([], $this->provider->searches);
        $this->assertSame([], $this->provider->fetched);
        $this->assertSame(0, $this->attachmentCount());
    }

    public function testOnWithoutAKeyIsStillOff(): void
    {
        $this->turnOn();

        $this->assertFalse($this->gifs()->enabled());
        $this->assertFalse($this->boot()['gifs_on']);
    }

    public function testOnWithAKeyIsOn(): void
    {
        $this->turnOn();
        $this->saveKey();

        $this->assertTrue($this->gifs()->enabled());
        $this->assertTrue($this->boot()['gifs_on']);
    }

    /* ------------------------------------------------------------ search */

    public function testSearchResultsPointAtChatNeverAtGiphy(): void
    {
        $this->turnOn();
        $this->saveKey();

        $raw = $this->chat->ajax_gif_search([], ['q' => 'happy dance']);
        $out = json_decode($raw, true);

        $this->assertTrue($out['ok']);
        $this->assertCount(1, $out['results']);
        $gif = $out['results'][0];
        $this->assertStringStartsWith('/chat/m~/gif/preview?u=', $gif['preview']);
        $this->assertSame('Happy Dance GIF', $gif['title']);
        $this->assertSame(100, $gif['width']);
        $this->assertSame(80, $gif['height']);
        $this->assertNotSame('', $gif['token']);
        $this->assertStringNotContainsStringIgnoringCase('giphy.com', $raw, 'the browser is handed a GIPHY address');
        $this->assertSame([['q' => 'happy dance', 'rating' => 'g', 'limit' => Gifs::RESULTS]], $this->provider->searches);
    }

    public function testTheRatingSettingIsPassedAndAnythingElseIsG(): void
    {
        $this->turnOn();
        $this->saveKey();
        $this->setting('chat_gif_rating', 'pg');
        $this->chat->ajax_gif_search([], ['q' => 'cat']);
        $this->setting('chat_gif_rating', 'r');
        $this->chat->ajax_gif_search([], ['q' => 'cat']);

        $this->assertSame(['pg', 'g'], array_column($this->provider->searches, 'rating'));
    }

    public function testAnEmptySearchAsksNobody(): void
    {
        $this->turnOn();
        $this->saveKey();

        $out = json_decode($this->chat->ajax_gif_search([], ['q' => '   ']), true);

        $this->assertSame(['ok' => true, 'results' => []], $out);
        $this->assertSame([], $this->provider->searches);
    }

    public function testSearchIsFloodLimited(): void
    {
        $this->turnOn();
        $this->saveKey();

        for ($i = 0; $i < Gifs::SEARCH_FLOOD_LIMIT; $i++) {
            $this->assertTrue(json_decode($this->chat->ajax_gif_search([], ['q' => 'cat']), true)['ok']);
        }
        $out = json_decode($this->chat->ajax_gif_search([], ['q' => 'cat']), true);

        $this->assertSame(['ok' => false, 'message' => Gifs::TOO_FAST], $out);
        $this->assertCount(Gifs::SEARCH_FLOOD_LIMIT, $this->provider->searches);
    }

    /* -------------------------------------------------------------- pick */

    public function testAPickStoresASealedAttachmentThatRoundTripsAndSends(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room  = $this->room();
        $token = $this->resultToken();

        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $token, 'title' => 'Happy Dance GIF']), true);

        $this->assertTrue($out['ok'], (string) ($out['message'] ?? ''));
        $a = $out['attachment'];
        $this->assertSame('gif-happy-dance-gif.gif', $a['name']);
        $this->assertSame('image/gif', $a['mime']);
        $this->assertSame(strlen($this->gif()), $a['size']);
        $this->assertTrue($a['is_image']);
        $this->assertSame([self::FULL], $this->provider->fetched);

        // on disk it is ciphertext, never the picture
        $row    = $this->db->select('SELECT * FROM chat_attachments WHERE chat_attachments_id = :id', ['id' => $a['id']], true);
        $folder = (new Attachments($this->core, $this->access(), $this->sealer()))->folder();
        $this->assertStringNotContainsString($this->gif(), (string) file_get_contents($folder . '/' . $row['stored_name']));
        $this->assertStringNotContainsString('happy', (string) $row['original_name']);

        [$bytes, $opened] = (new Attachments($this->core, $this->access(), $this->sealer()))->fetch($a['id']);
        $this->assertSame($this->gif(), $bytes);
        $this->assertSame('gif-happy-dance-gif.gif', $opened['name']);

        // and it goes out as a message of its own
        $sent = json_decode($this->chat->ajax_send([], ['conversation_id' => $room, 'body' => '', 'attachment_ids' => [$a['id']]]), true);
        $this->assertTrue($sent['ok'], json_encode($sent));
        $this->assertSame([$a['id']], array_column($sent['message']['attachments'], 'id'));
    }

    public function testAWebpIsStoredAsAWebp(): void
    {
        $this->turnOn();
        $this->saveKey();
        $this->provider->bytes[self::FULL] = $this->webp();

        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $this->room(), 'token' => $this->resultToken(), 'title' => '']), true);

        $this->assertTrue($out['ok']);
        $this->assertSame('gif.webp', $out['attachment']['name']);
        $this->assertSame('image/webp', $out['attachment']['mime']);
    }

    public function testATamperedTokenIsRefusedAndNothingIsFetched(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room  = $this->room();
        $token = $this->resultToken();
        [$payload, $mac] = explode('.', $token);

        $other   = self::b64(Gifs::FULL . '|' . $this->now . '|https://media1.giphy.com/media/zzz/other.gif');
        $flipped = $mac[0] === 'A' ? 'B' . substr($mac, 1) : 'A' . substr($mac, 1);

        foreach ([$other . '.' . $mac, $payload . '.' . $flipped, $payload, '', 'a.b.c', self::FULL] as $bad) {
            $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $bad, 'title' => 'x']), true);
            $this->assertSame(['ok' => false, 'message' => Gifs::GONE], $out, $bad);
            $this->assertSame(400, $this->chat->response_status);
        }

        $this->assertSame([], $this->provider->fetched);
        $this->assertSame(0, $this->attachmentCount());
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $this->turnOn();
        $this->saveKey();
        $token = $this->resultToken();
        $this->now += Gifs::TOKEN_TTL + 1;

        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $this->room(), 'token' => $token, 'title' => 'x']), true);

        $this->assertSame(['ok' => false, 'message' => Gifs::GONE], $out);
        $this->assertSame([], $this->provider->fetched);
    }

    public function testAPreviewTokenCannotPickAndAPickTokenCannotPreview(): void
    {
        $this->turnOn();
        $this->saveKey();
        $gifs = $this->gifs();

        $this->assertNull($gifs->verify((string) $gifs->sign(self::PREVIEW, Gifs::PREVIEW), Gifs::FULL));
        $this->assertNull($gifs->verify((string) $gifs->sign(self::FULL, Gifs::FULL), Gifs::PREVIEW));
        $this->assertSame(self::FULL, $gifs->verify((string) $gifs->sign(self::FULL, Gifs::FULL), Gifs::FULL));
    }

    public function testANonGiphyHostIsRefusedEvenWhenSigned(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room = $this->room();

        $this->assertNull($this->gifs()->sign('https://evil.example/x.gif', Gifs::FULL));

        // a correctly signed token for a host the rule refuses: verify() checks the host itself
        $key = hash_hmac('sha256', Gifs::KEY_LABEL, (string) Secrets::key($this->scratch), true);
        foreach (['https://evil.example/x.gif', 'http://media1.giphy.com/x.gif', 'https://giphy.com.evil.example/x.gif',
                  'https://user@media1.giphy.com/x.gif', 'https://media1.giphy.com:8443/x.gif', 'https://api.giphy.com.example/x.gif'] as $url) {
            $payload = Gifs::FULL . '|' . $this->now . '|' . $url;
            $token   = self::b64($payload) . '.' . self::b64(hash_hmac('sha256', $payload, $key, true));
            $this->provider->bytes[$url] = $this->gif();

            $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $token, 'title' => 'x']), true);
            $this->assertSame(['ok' => false, 'message' => Gifs::GONE], $out, $url);
        }

        $this->assertSame([], $this->provider->fetched);
    }

    public function testTheHostRules(): void
    {
        foreach (['https://media0.giphy.com/media/a/b.gif', 'https://i.giphy.com/a.webp', 'https://MEDIA2.giphy.com/a.gif?x=1'] as $ok) {
            $this->assertTrue(GiphyProvider::is_media_url($ok), $ok);
        }
        foreach (['http://media0.giphy.com/a.gif', 'https://giphy.com/a.gif', 'https://evilgiphy.com/a.gif',
                  'https://media0.giphy.com.evil.example/a.gif', 'https://a:b@media0.giphy.com/a.gif',
                  'https://media0.giphy.com:443/a.gif', 'https://media0.giphy.com\\@evil.example/a.gif',
                  'https://media0.giphy.com/a b.gif', '//media0.giphy.com/a.gif', 'ftp://media0.giphy.com/a.gif', ''] as $bad) {
            $this->assertFalse(GiphyProvider::is_media_url($bad), $bad);
        }

        $this->assertTrue(GiphyProvider::is_api_url('https://api.giphy.com/v1/gifs/search?q=a'));
        foreach (['https://media0.giphy.com/v1/gifs/search', 'http://api.giphy.com/v1/gifs/search',
                  'https://api.giphy.com:8443/v1/gifs/search', 'https://x@api.giphy.com/v1/gifs/search',
                  'https://api.giphy.com/v2/other'] as $bad) {
            $this->assertFalse(GiphyProvider::is_api_url($bad), $bad);
        }
    }

    public function testANonImageResponseIsRefusedAndNothingIsStored(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room = $this->room();

        $this->provider->bytes[self::FULL] = '<html><script>alert(1)</script></html>';
        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $this->resultToken(), 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Gifs::NOT_FETCHED], $out);

        $this->provider->bytes[self::FULL] = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $this->resultToken(), 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Gifs::NOT_FETCHED], $out, 'a PNG is not a GIF');

        unset($this->provider->bytes[self::FULL]);
        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $this->resultToken(), 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Gifs::NOT_FETCHED], $out);

        $this->assertSame(0, $this->attachmentCount());
    }

    public function testAPickOverTheUploadLimitFetchesNothing(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room  = $this->room();
        $token = $this->resultToken();
        for ($i = 0; $i < Attachments::FLOOD_LIMIT; $i++) {
            $this->flood->register(Attachments::FLOOD_EVENT, '42', Attachments::FLOOD_WINDOW);
        }

        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $room, 'token' => $token, 'title' => 'x']), true);

        $this->assertSame(['ok' => false, 'message' => Attachments::TOO_FAST], $out);
        $this->assertSame([], $this->provider->fetched);
        $this->assertSame(0, $this->attachmentCount());
    }

    public function testReadabilityDecidesFirstThenPosting(): void
    {
        $this->turnOn();
        $this->saveKey();
        $closed = $this->room('Staff', '7', '7');

        // a room I can't read: NOT_THERE, whatever the token
        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $closed, 'token' => 'junk', 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Access::NOT_THERE], $out);
        $this->assertSame(403, $this->chat->response_status);
        $out = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => 99999, 'token' => $this->resultToken(), 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => Access::NOT_THERE], $out);

        // a room I can read but not post in: the posting refusal, still before the token
        $readOnly = $this->room('Announcements', '', '7');
        $conv     = (new Access($this->core, $this->chat->module_config['roles']))->conversation($readOnly);
        $out      = json_decode($this->chat->ajax_gif_pick([], ['conversation_id' => $readOnly, 'token' => 'junk', 'title' => 'x']), true);
        $this->assertSame(['ok' => false, 'message' => $this->access()->why_not_post($conv)], $out);

        $this->assertSame([], $this->provider->fetched);
        $this->assertSame(0, $this->attachmentCount());
    }

    public function testSignedOutAndAGuestAreRefused(): void
    {
        $this->turnOn();
        $this->saveKey();
        $room  = $this->room();
        $token = $this->resultToken();
        $preview = (string) $this->gifs()->sign(self::PREVIEW, Gifs::PREVIEW);

        $_SESSION = ['db_hits' => 0];
        $this->core->session = &$_SESSION;
        foreach (['ajax_gif_search', 'ajax_gif_pick'] as $method) {
            json_decode($this->chat->$method([], ['q' => 'cat', 'conversation_id' => $room, 'token' => $token, 'title' => 'x']), true);
            $this->assertSame(401, $this->chat->response_status, $method);
        }
        $this->assertSame(404, $this->gifs()->preview($preview)['status']);

        Guest::start('chat_test', 5, ['label' => 'Visitor']);
        $this->assertSame(404, $this->gifs()->preview($preview)['status']);
        $this->assertSame([], $this->provider->fetched);
    }

    /* ----------------------------------------------------------- preview */

    public function testAPreviewIsServedWithLockedDownHeaders(): void
    {
        $this->turnOn();
        $this->saveKey();

        $response = $this->gifs()->preview((string) $this->gifs()->sign(self::PREVIEW, Gifs::PREVIEW));

        $this->assertSame(200, $response['status']);
        $this->assertSame($this->gif(), $response['body']);
        $this->assertContains('Content-Type: image/gif', $response['headers']);
        $this->assertContains('X-Content-Type-Options: nosniff', $response['headers']);
        $this->assertContains('Cache-Control: private, max-age=3600', $response['headers']);
        $this->assertContains("Content-Security-Policy: default-src 'none'; sandbox", $response['headers']);
        $this->assertContains('Content-Disposition: inline', $response['headers']);
        $this->assertSame([self::PREVIEW], $this->provider->fetched);
    }

    public function testPreviewsAreFloodLimitedPerFetchAttempted(): void
    {
        $this->turnOn();
        $this->saveKey();
        $gifs  = $this->gifs();
        $token = (string) $gifs->sign(self::PREVIEW, Gifs::PREVIEW);

        // a fetch that comes back with nothing still counts
        $bytes = $this->provider->bytes[self::PREVIEW];
        unset($this->provider->bytes[self::PREVIEW]);
        $this->assertSame(404, $gifs->preview($token)['status']);
        $this->provider->bytes[self::PREVIEW] = $bytes;

        for ($i = 1; $i < Gifs::PREVIEW_FLOOD_LIMIT; $i++) {
            $this->assertSame(200, $gifs->preview($token)['status'], (string) $i);
        }
        $this->assertCount(Gifs::PREVIEW_FLOOD_LIMIT, $this->provider->fetched);

        $over = $gifs->preview($token);
        $this->assertSame(404, $over['status']);
        $this->assertSame(Attachments::NOT_FOUND, $over['body']);
        $this->assertCount(Gifs::PREVIEW_FLOOD_LIMIT, $this->provider->fetched, 'over the limit, nothing is fetched');

        // a bad token is refused before the counter: it never spends anyone's allowance
        $this->flood = new \Tests\Support\MemoryFlood();
        $this->gifs()->preview('junk');
        $this->assertSame(200, $this->gifs()->preview($token)['status']);
    }

    public function testABadOrExpiredPreviewTokenIsAPlain404(): void
    {
        $this->turnOn();
        $this->saveKey();
        $token = (string) $this->gifs()->sign(self::PREVIEW, Gifs::PREVIEW);

        foreach (['', 'junk', $token . 'x'] as $bad) {
            $response = $this->gifs()->preview($bad);
            $this->assertSame(404, $response['status'], $bad);
            $this->assertSame(Attachments::NOT_FOUND, $response['body']);
            $this->assertContains('Content-Type: text/plain; charset=utf-8', $response['headers']);
        }

        $this->now += Gifs::TOKEN_TTL + 1;
        $this->assertSame(404, $this->gifs()->preview($token)['status']);

        $this->provider->bytes[self::PREVIEW] = '<svg onload="alert(1)"></svg>';
        $this->now = time();
        $this->assertSame(404, $this->gifs()->preview((string) $this->gifs()->sign(self::PREVIEW, Gifs::PREVIEW))['status']);
    }

    /* ----------------------------------------------------- GiphyProvider */

    public function testGiphySearchCallsOnlyTheApiHostAndKeepsOnlyGiphyMedia(): void
    {
        $asked = [];
        $giphy = new GiphyProvider('KEY123', function (string $url) use (&$asked): ?array {
            $asked[] = $url;

            return ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['data' => [
                ['id' => 'a1', 'title' => 'Wave', 'images' => [
                    'fixed_width_small' => ['url' => 'https://media2.giphy.com/media/a1/100w.gif', 'width' => '100', 'height' => '56'],
                    'downsized'         => ['url' => 'https://media2.giphy.com/media/a1/giphy-downsized.gif'],
                ]],
                ['id' => 'evil', 'title' => 'Evil', 'images' => [
                    'fixed_width_small' => ['url' => 'https://evil.example/100w.gif', 'width' => '100', 'height' => '56'],
                    'downsized'         => ['url' => 'https://media2.giphy.com/media/e/giphy-downsized.gif'],
                ]],
                ['id' => 'broken'],
            ]])];
        });

        $results = $giphy->search('hi there', 'pg', 24);

        $this->assertCount(1, $asked);
        $parts = parse_url($asked[0]);
        parse_str($parts['query'], $query);
        $this->assertSame('https', $parts['scheme']);
        $this->assertSame('api.giphy.com', $parts['host']);
        $this->assertSame('/v1/gifs/search', $parts['path']);
        $this->assertSame(['api_key' => 'KEY123', 'q' => 'hi there', 'limit' => '24', 'rating' => 'pg', 'lang' => 'en'], $query);

        $this->assertSame([[
            'id' => 'a1', 'title' => 'Wave',
            'preview_url' => 'https://media2.giphy.com/media/a1/100w.gif',
            'full_url'    => 'https://media2.giphy.com/media/a1/giphy-downsized.gif',
            'width' => 100, 'height' => 56,
        ]], $results);
    }

    public function testGiphySearchSurvivesAFailure(): void
    {
        foreach ([null, ['status' => 500, 'type' => 'text/html', 'body' => 'oops'], ['status' => 200, 'type' => 'application/json', 'body' => 'not json']] as $answer) {
            $giphy = new GiphyProvider('KEY', static fn(string $url): ?array => $answer);
            $this->assertSame([], $giphy->search('cat', 'g'));
        }
    }

    public function testGiphyFetchTakesOnlyGifsAndWebpsUnderTheCapFromGiphyMedia(): void
    {
        $answers = [];
        $giphy   = new GiphyProvider('KEY', function (string $url) use (&$answers): ?array {
            return $answers[$url] ?? null;
        });
        $url = 'https://media0.giphy.com/media/a/giphy.gif';

        $answers[$url] = ['status' => 200, 'type' => 'image/gif', 'body' => $this->gif()];
        $this->assertSame($this->gif(), $giphy->fetch($url));

        $answers[$url] = ['status' => 200, 'type' => 'image/webp', 'body' => $this->webp()];
        $this->assertSame($this->webp(), $giphy->fetch($url));

        // the type the server claims means nothing; the bytes decide
        $answers[$url] = ['status' => 200, 'type' => 'image/gif', 'body' => '<html></html>'];
        $this->assertNull($giphy->fetch($url));

        $answers[$url] = ['status' => 404, 'type' => 'image/gif', 'body' => $this->gif()];
        $this->assertNull($giphy->fetch($url));

        $answers[$url] = ['status' => 200, 'type' => 'image/gif', 'body' => $this->gif() . str_repeat("\0", GifProvider::MAX_BYTES)];
        $this->assertNull($giphy->fetch($url), 'over the cap');

        $answers['https://evil.example/a.gif'] = ['status' => 200, 'type' => 'image/gif', 'body' => $this->gif()];
        $this->assertNull($giphy->fetch('https://evil.example/a.gif'));
    }

    /* ------------------------------------------------------------- probe */

    public function testTheProbeSaysNoKeyThroughTheRegistry(): void
    {
        $entry = Integrations::normalize($this->moduleConfig()['integrations']['giphy'], 'giphy', 'Chat');

        $this->assertSame(Chat::class, Integrations::provider_class($entry));
        $this->assertSame([null, 'No key saved yet.'], Integrations::probe($this->core, $entry));
    }

    public function testTheProbeAnswersAcceptedAndRefused(): void
    {
        $this->saveKey();
        $entry = Integrations::normalize($this->moduleConfig()['integrations']['giphy'], 'giphy', 'Chat');
        $asked = [];

        $ok = Chat::probe_giphy($this->core, $entry, function (string $url) use (&$asked): ?array {
            $asked[] = $url;

            return ['status' => 200, 'type' => 'application/json', 'body' => '{"data":[]}'];
        });
        $this->assertSame([true, 'GIPHY answered.'], $ok);
        $this->assertTrue(GiphyProvider::is_api_url($asked[0]));
        $this->assertStringContainsString('api_key=test-giphy-key', $asked[0]);

        $refused = Chat::probe_giphy($this->core, $entry, static fn(string $url): ?array => ['status' => 403, 'type' => 'application/json', 'body' => '{}']);
        $this->assertSame([false, 'GIPHY refused the key (403).'], $refused);

        $away = Chat::probe_giphy($this->core, $entry, static fn(string $url): ?array => null);
        $this->assertSame(false, $away[0]);
        $this->assertStringNotContainsString('test-giphy-key', $away[1]);
    }

    public function testTheIntegrationIsDeclared(): void
    {
        $this->assertSame([
            'label'        => 'GIPHY (GIF search in Chat)',
            'kind'         => 'none',
            'secrets'      => ['api_key' => ['label' => 'API key', 'required' => true]],
            'provider'     => 'Chat',
            'probe'        => 'probe_giphy',
            'probe_static' => true,
            'roles'        => [1, 2],
        ], $this->moduleConfig()['integrations']['giphy']);
    }

    /* ----------------------------------------------------------- helpers */

    private function gifs(): Gifs
    {
        return new Gifs($this->core, $this->access(), new Attachments($this->core, $this->access(), $this->sealer(), null, $this->flood, self::fixedIni()),
            $this->provider, '/chat/m~/gif/preview', fn(): int => $this->now, $this->flood);
    }

    /** The pick token the search handler hands the browser for the one result. */
    private function resultToken(): string
    {
        $results = json_decode($this->chat->ajax_gif_search([], ['q' => 'happy']), true)['results'] ?? [];

        return (string) ($results[0]['token'] ?? '');
    }

    private function boot(): array
    {
        $html = $this->chat->rout_index([], []);
        preg_match('#<script type="application/json" id="chat-boot">(.*?)</script>#s', $html, $m);

        return json_decode($m[1], true);
    }

    private function turnOn(): void
    {
        $this->setting('chat_gifs', '1');
    }

    private function setting(string $key, string $value): void
    {
        $this->db->delete('DELETE FROM core_settings WHERE setting_key = :k', ['k' => $key]);
        $this->db->insert(
            'INSERT INTO core_settings (setting_key, setting_value, date_updated) VALUES (:k, :v, :now)',
            ['k' => $key, 'v' => $value, 'now' => date('Y-m-d H:i:s')]
        );
        Settings::forget();
    }

    /** The GIPHY key in core's encrypted store, the way the Integrations screen saves it. */
    private function saveKey(): void
    {
        $this->db->insert(
            "INSERT INTO core_integration_secrets (integration_key, secret_name, secret_value) VALUES ('giphy', 'api_key', :v)",
            ['v' => Secrets::encrypt_with('test-giphy-key', (string) Secrets::key($this->scratch))]
        );
    }

    private function attachmentCount(): int
    {
        return (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_attachments', [], true)['n'];
    }

    private function moduleConfig(): array
    {
        $config = [];
        include Paths::module('Chat') . '/config.php';

        return $config;
    }

    private function gif(): string
    {
        return (string) base64_decode(self::GIF);
    }

    private function webp(): string
    {
        return 'RIFF' . pack('V', 26) . 'WEBPVP8L' . pack('V', 14) . "\x2f\x00\x00\x00\x00\x07\x10\x11\x11\x88\x88\xfe\x07\x00";
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
