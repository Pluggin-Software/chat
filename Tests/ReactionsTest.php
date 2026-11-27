<?php
declare(strict_types=1);

namespace estuaries_modules\Chat\Tests;

use estuaries\Settings;
use estuaries_modules\Chat\Access;
use estuaries_modules\Chat\Reactions;
use estuaries_modules\Chat\Tests\Support\ChatHarness;
use estuaries_modules\Chat\Tests\Support\ChatParts;
use PHPUnit\Framework\TestCase;

/**
 * Reactions::toggle() and mine(): a fixed set of eight emoji, one row per
 * person per emoji per message, the counts cached as JSON on
 * chat_messages.reaction_counts and changed_at bumped so a poll notices.
 */
final class ReactionsTest extends TestCase
{
    use ChatHarness;
    use ChatParts;

    protected function setUp(): void
    {
        $this->setUpChat();
        Settings::forget();
        $this->setUpParts();
        $this->user(42, 'Ada', 'Lovelace');
        $this->user(43, 'Ben', 'Franklin');
    }

    protected function tearDown(): void
    {
        $this->tearDownChat();
        Settings::forget();
    }

    public function testTogglingOnAddsARowAndACount(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];

        $result = $this->reactions()->toggle($id, '👍');

        $this->assertTrue($result['ok']);
        $this->assertSame(['👍' => 1], $result['counts']);
        $this->assertSame(['👍'], $result['mine']);
        $row = $this->db->select('SELECT reaction_counts FROM chat_messages WHERE chat_messages_id = :id', ['id' => $id], true);
        $this->assertSame(['👍' => 1], json_decode((string) $row['reaction_counts'], true));
    }

    public function testTogglingTheSameEmojiAgainRemovesIt(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];
        $this->reactions()->toggle($id, '👍');

        $result = $this->reactions()->toggle($id, '👍');

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['counts']);
        $this->assertSame([], $result['mine']);
        $row = $this->db->select('SELECT reaction_counts FROM chat_messages WHERE chat_messages_id = :id', ['id' => $id], true);
        $this->assertNull($row['reaction_counts']);
        $this->assertSame(
            0,
            (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reactions WHERE message_id = :m', ['m' => $id], true)['n']
        );
    }

    public function testCountsJoinTwoUsersOnTheSameEmojiAndStayApartOnDifferentOnes(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];

        $this->reactions()->toggle($id, '👍');

        $this->actAs(43, [3]);
        $result = $this->reactions()->toggle($id, '👍');
        $this->assertSame(['👍' => 2], $result['counts']);
        $this->assertSame(['👍'], $result['mine']);

        $result = $this->reactions()->toggle($id, '❤️');
        $counts = $result['counts'];
        ksort($counts);
        $this->assertSame(['❤️' => 1, '👍' => 2], $counts);
        $this->assertEqualsCanonicalizing(['👍', '❤️'], $result['mine']);

        // 43 (still acting) holds both; 42 only ever reacted with 👍
        $this->assertEqualsCanonicalizing(['👍', '❤️'], $this->reactions()->mine([$id])[$id] ?? []);
        $this->actAs(42, [3]);
        $this->assertSame(['👍'], $this->reactions()->mine([$id])[$id] ?? []);
    }

    public function testAnEmojiOutsideTheAllowedSetIsRefused(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];

        $result = $this->reactions()->toggle($id, '🚀');

        $this->assertFalse($result['ok']);
        $this->assertSame("That reaction isn't available", $result['message']);
        $this->assertSame(
            0,
            (int) $this->db->select('SELECT COUNT(*) AS n FROM chat_reactions WHERE message_id = :m', ['m' => $id], true)['n']
        );
    }

    public function testANonReaderIsRefused(): void
    {
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $id   = $this->messages()->send($room, 'staff only')['id'];

        $this->actAs(43, [3]); // no role 7: cannot read the room
        $result = $this->reactions()->toggle($id, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testAMutedUserIsRefused(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];
        $this->mute(42);

        $result = $this->reactions()->toggle($id, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame("You've been muted", $result['message']);
    }

    public function testADeletedMessageIsRefused(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'gone soon')['id'];
        $this->messages()->delete($id);

        $result = $this->reactions()->toggle($id, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame('That message was deleted.', $result['message']);
    }

    public function testAMessageThatIsNotThereIsRefused(): void
    {
        $result = $this->reactions()->toggle(999999, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    /**
     * Readability decides before deleted status is ever revealed: a
     * deleted message in a conversation I cannot read answers the same
     * NOT_THERE as one that never existed — never "That message was
     * deleted.", which would tell a non-reader the id exists.
     */
    public function testADeletedMessageInAConversationICannotReadAnswersNotThere(): void
    {
        $this->actAs(42, [3, 7]);
        $room = $this->room('Staff', '7', '7');
        $id   = $this->messages()->send($room, 'staff only')['id'];
        $this->messages()->delete($id);

        $this->actAs(43, [3]); // no role 7: cannot read the room
        $result = $this->reactions()->toggle($id, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame(Access::NOT_THERE, $result['message']);
    }

    public function testSigningOutIsRefused(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];
        $_SESSION['user'] = ['user_id' => 0];
        $this->core->session = &$_SESSION;

        $result = $this->reactions()->toggle($id, '👍');

        $this->assertFalse($result['ok']);
        $this->assertSame('Sign in to react', $result['message']);
    }

    public function testChangedAtIsBumpedSoAPollPicksItUp(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'the buoy reading')['id'];
        $this->db->update(
            'UPDATE chat_messages SET changed_at = :t WHERE chat_messages_id = :id',
            ['t' => date('Y-m-d H:i:s', time() - 3600), 'id' => $id]
        );

        $this->reactions()->toggle($id, '👍');

        $row = $this->db->select('SELECT changed_at FROM chat_messages WHERE chat_messages_id = :id', ['id' => $id], true);
        $this->assertGreaterThan(time() - 5, strtotime($row['changed_at']));
    }

    public function testMineAnswersSeveralMessagesInOneQuery(): void
    {
        $room = $this->room();
        $a = $this->messages()->send($room, 'one')['id'];
        $b = $this->messages()->send($room, 'two')['id'];
        $c = $this->messages()->send($room, 'three')['id'];
        $this->reactions()->toggle($a, '👍');
        $this->reactions()->toggle($b, '🎉');
        $before = $_SESSION['db_hits'];

        $mine = $this->reactions()->mine([$a, $b, $c]);

        $this->assertSame(1, $_SESSION['db_hits'] - $before, 'one query for the whole page');
        $this->assertSame(['👍'], $mine[$a] ?? []);
        $this->assertSame(['🎉'], $mine[$b] ?? []);
        $this->assertArrayNotHasKey($c, $mine);
    }

    public function testMineAnswersNothingForNobodySignedIn(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'one')['id'];
        $this->reactions()->toggle($id, '👍');
        $_SESSION['user'] = ['user_id' => 0];
        $this->core->session = &$_SESSION;

        $this->assertSame([], $this->reactions()->mine([$id]));
    }

    /** Presenter::messages() wires my_reactions the way it wires attachments. */
    public function testPresenterAttachesMyReactionsToEachMessage(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'hi there')['id'];
        $this->reactions()->toggle($id, '👍');
        $this->actAs(43, [3]);
        $this->reactions()->toggle($id, '👍');
        $this->reactions()->toggle($id, '🎉');

        $presented = $this->messages()->message($id);
        $reactions = $presented['reactions'];
        ksort($reactions);

        $this->assertSame(['🎉' => 1, '👍' => 2], $reactions);
        $this->assertEqualsCanonicalizing(['👍', '🎉'], $presented['my_reactions']);
    }

    public function testADeletedMessageHasNoReactionsOrMyReactions(): void
    {
        $room = $this->room();
        $id   = $this->messages()->send($room, 'hi there')['id'];
        $this->reactions()->toggle($id, '👍');

        $this->messages()->delete($id);

        $presented = $this->messages()->message($id);
        $this->assertSame([], $presented['reactions']);
        $this->assertSame([], $presented['my_reactions']);
    }
}
