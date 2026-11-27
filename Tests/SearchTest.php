<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\ChatSearch;
use estuaries_modules\Chat\Messages;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Whole-word search (ChatSearch, over the chat_tokens hash index) and the
 * composer's @-completion (Chat::ajax_members), plus the page's ajax_search
 * and ajax_open(around_id) endpoints that put the two in front of a person.
 */
final class SearchTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->wireChat();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
        $this->user(44, 'Cleo', 'Patra');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    private function call(string $method, array $post = []): array
    {
        $out = $this->chat->$method([], $post);
        $this->assertIsString($out, "{$method}() answered a non-string");
        $data = json_decode($out, true);
        $this->assertIsArray($data, "{$method}() answered something that is not JSON: {$out}");

        return $data;
    }

    /* ------------------------------------------------------- ChatSearch */

    public function testAndSemanticsRequireEveryWord(): void
    {
        $room = $this->room();
        $this->messages()->send($room, 'the budget meeting is at noon');
        $this->messages()->send($room, 'the budget report is due');
        $this->messages()->send($room, 'the meeting notes are posted');

        $results = $this->search()->search('budget meeting');

        $this->assertSame(['the budget meeting is at noon'], array_column($results, 'body'));
    }

    public function testNeverReturnsAMessageFromAConversationICannotRead(): void
    {
        $mine = $this->room('Open');
        $this->messages()->send($mine, 'budget meeting notes here');

        $this->actAs(43, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $this->messages()->send($locked, 'budget meeting notes here');
        $this->actAs(42, [3]);

        $results = $this->search()->search('budget meeting');

        $this->assertSame([$mine], array_values(array_unique(array_column($results, 'conversation_id'))));
    }

    public function testASingleConversationIsIgnoredWhenICannotReadIt(): void
    {
        $mine = $this->room('Open');
        $this->messages()->send($mine, 'budget meeting notes here');

        $this->actAs(43, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $this->messages()->send($locked, 'budget meeting notes here');
        $this->actAs(42, [3]);

        // asked for the locked room specifically — answers nothing, never
        // falling back to searching everywhere I can read
        $this->assertSame([], $this->search()->search('budget meeting', $locked));
        // asked for my own room — narrows to it, same as asking for nothing
        $this->assertSame([$mine], array_column($this->search()->search('budget meeting', $mine), 'conversation_id'));
    }

    public function testDeletedMessagesAreNotFound(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'the buoy reading is odd')['id'];

        $this->messages()->delete($id);

        $this->assertSame([], $this->search()->search('buoy reading'));
    }

    public function testAnEditedMessageIsFoundByItsNewWordOnly(): void
    {
        $room = $this->room();
        $id = $this->messages()->send($room, 'the buoy reading is odd')['id'];

        $this->messages()->edit($id, 'the sensor reading is odd');

        $this->assertSame([], $this->search()->search('buoy'));
        $this->assertSame(['the sensor reading is odd'], array_column($this->search()->search('sensor'), 'body'));
    }

    public function testPagingByBeforeId(): void
    {
        $room = $this->room();
        $ids  = [];
        for ($i = 1; $i <= ChatSearch::PAGE + 5; $i++) {
            $this->flood->time += 10;
            $ids[] = $this->messages()->send($room, "buoy reading number {$i}")['id'];
        }

        $first = $this->search()->search('buoy');
        $this->assertCount(ChatSearch::PAGE, $first);
        $this->assertSame(array_reverse(array_slice($ids, 5)), array_column($first, 'id'));

        $second = $this->search()->search('buoy', 0, $first[count($first) - 1]['id']);
        $this->assertSame(array_reverse(array_slice($ids, 0, 5)), array_column($second, 'id'));
    }

    public function testATwoLetterQueryReturnsNoResults(): void
    {
        $room = $this->room();
        $this->messages()->send($room, 'ok go');

        $this->assertSame([], $this->search()->search('ok'));
    }

    public function testResultsCarryTheConversationNameAndKind(): void
    {
        $room = $this->room('Lab Notes');
        $this->messages()->send($room, 'the buoy reading is odd');

        $results = $this->search()->search('buoy');

        $this->assertSame('Lab Notes', $results[0]['conversation_name']);
        $this->assertSame('room', $results[0]['conversation_kind']);
    }

    /* --------------------------------------------------------- ajax_search */

    public function testAjaxSearchAnswersResultsOverEverythingIMayRead(): void
    {
        $room = $this->room('Lab Notes');
        $this->messages()->send($room, 'the buoy reading is odd');

        $out = $this->call('ajax_search', ['q' => 'buoy reading']);

        $this->assertTrue($out['ok']);
        $this->assertSame(['the buoy reading is odd'], array_column($out['results'], 'body'));
        $this->assertSame('Lab Notes', $out['results'][0]['conversation_name']);
    }

    public function testAjaxSearchOverAConversationICannotReadAnswersNothing(): void
    {
        $this->actAs(43, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $this->messages()->send($locked, 'budget meeting notes here');
        $this->actAs(42, [3]);

        $out = $this->call('ajax_search', ['q' => 'budget meeting', 'conversation_id' => $locked]);

        $this->assertTrue($out['ok']);
        $this->assertSame([], $out['results']);
    }

    /* -------------------------------------------------------- ajax_members */

    public function testAjaxMembersOffersReadersOfTheRoomMatchingQ(): void
    {
        $room = $this->room();

        $out = $this->call('ajax_members', ['conversation_id' => $room, 'q' => 'ben']);

        $this->assertTrue($out['ok']);
        $this->assertSame([['id' => 43, 'name' => 'Ben Franklin']], $out['people']);
    }

    public function testAjaxMembersNeverSuggestsMyselfOrAConversationICannotRead(): void
    {
        $room = $this->room();
        $this->assertSame([], $this->call('ajax_members', ['conversation_id' => $room, 'q' => 'ada'])['people']);

        $locked = $this->room('Board', '777', '777');
        $out = $this->call('ajax_members', ['conversation_id' => $locked, 'q' => 'ben']);
        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(Access::NOT_THERE, $out['message']);
    }

    public function testAjaxMembersLeavesOutAnyoneBlockedEitherWay(): void
    {
        $room = $this->room();
        $this->block(42, 43);   // I blocked Ben
        $this->user(45, 'Ben', 'Carter');
        $this->block(45, 42);   // Ben Carter blocked me

        $out = $this->call('ajax_members', ['conversation_id' => $room, 'q' => 'ben']);

        $this->assertSame([], $out['people']);
    }

    public function testAjaxMembersOnlyOffersSomeoneWhoCanActuallyReadTheRoom(): void
    {
        $this->user(46, 'Bram', 'Reader');
        $this->db->insert('INSERT INTO user_roles_lu (user_id, user_roles_id) VALUES (46, 777)', []);
        $this->actAs(42, [3, 777]);
        $room = $this->room('Board', '777', '777');

        $out = $this->call('ajax_members', ['conversation_id' => $room, 'q' => 'bram']);
        $this->assertSame([['id' => 46, 'name' => 'Bram Reader']], $out['people']);

        // Ben has no role 777, so he cannot read the room and is never offered
        $this->assertSame([], $this->call('ajax_members', ['conversation_id' => $room, 'q' => 'ben'])['people']);
    }

    /* -------------------------------------------------- ajax_open(around_id) */

    public function testOpeningAroundAMessageLoadsBothSidesOfIt(): void
    {
        $room = $this->room();
        $ids  = [];
        for ($i = 1; $i <= 10; $i++) {
            $this->flood->time += 10;
            $ids[] = $this->call('ajax_send', ['conversation_id' => $room, 'body' => "m{$i}"])['message']['id'];
        }

        $middle = $ids[4]; // m5

        $out = $this->call('ajax_open', ['conversation_id' => $room, 'around_id' => $middle]);

        $this->assertTrue($out['ok']);
        $this->assertContains($middle, array_column($out['messages'], 'id'));
        $this->assertSame($ids, array_column($out['messages'], 'id'));
        $this->assertFalse($out['has_earlier']);
    }

    public function testOpeningAroundAnOldMessageSaysThereIsMoreEarlier(): void
    {
        $room = $this->room();
        $ids  = [];
        // more than Messages::PAGE messages before the target, so its own
        // "before" window (capped at Messages::PAGE) does not reach the start
        for ($i = 1; $i <= Messages::PAGE + 20; $i++) {
            $this->flood->time += 10;
            $ids[] = $this->messages()->send($room, "m{$i}")['id'];
        }

        $target = $ids[count($ids) - 5]; // near the newest end, far from the start

        $out = $this->call('ajax_open', ['conversation_id' => $room, 'around_id' => $target]);

        $this->assertTrue($out['ok']);
        $this->assertTrue($out['has_earlier']);
        $this->assertContains($target, array_column($out['messages'], 'id'));
    }

    public function testOpeningAroundAMessageInAConversationICannotReadIsRefused(): void
    {
        $this->actAs(43, [3, 777]);
        $locked = $this->room('Board', '777', '777');
        $mid = $this->messages()->send($locked, 'board only')['id'];
        $this->actAs(42, [3]);

        $out = $this->call('ajax_open', ['conversation_id' => $locked, 'around_id' => $mid]);

        $this->assertSame(403, $this->chat->response_status);
        $this->assertSame(Access::NOT_THERE, $out['message']);
    }
}
