<?php

declare(strict_types=1);

namespace EmailValidator\Tests\Smtp;

use EmailValidator\Smtp\SmtpReply;
use EmailValidator\Tests\Support\ScriptedSmtpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmtpReplyTest extends TestCase
{
    /**
     * @param list<string> $lines
     */
    #[DataProvider('replies')]
    public function testReadsReply(array $lines, int $code, string $text): void
    {
        $smtpReply = $this->read($lines);

        $this->assertSame($code, $smtpReply->code);
        $this->assertSame($text, $smtpReply->text);
    }

    /**
     * @return iterable<string, array{list<string>, int, string}>
     */
    public static function replies(): iterable
    {
        yield 'single line' => [['250 OK'], 250, 'OK'];
        yield 'code only' => [['250'], 250, ''];
        yield 'multi line' => [['250-mx.example.com', '250-SIZE 1000', '250 HELP'], 250, 'mx.example.com SIZE 1000 HELP'];
        yield 'connection lost' => [[], 0, ''];
        yield 'connection lost halfway' => [['250-mx.example.com'], 0, ''];
        yield 'not SMTP' => [['HTTP/1.1 400 Bad Request'], 0, ''];
        yield 'control characters' => [["550 a\x1b[31m\rb\xff"], 550, 'a?[31m?b?'];
        yield 'endless reply' => [array_fill(0, 200, '250-x'), 0, ''];
    }

    public function testTruncatesLongText(): void
    {
        $this->assertSame(1000, strlen($this->read(['250 ' . str_repeat('a', 2000)])->text));
    }

    #[DataProvider('unknownRecipients')]
    public function testRecognizesUnknownRecipient(int $code, string $text, bool $expected): void
    {
        $this->assertSame($expected, (new SmtpReply($code, $text))->isUnknownRecipient());
    }

    /**
     * @return iterable<string, array{int, string, bool}>
     */
    public static function unknownRecipients(): iterable
    {
        yield 'Gmail' => [550, '5.1.1 The email account that you tried to reach does not exist.', true];
        yield 'Exchange' => [550, '5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient not found', true];
        yield 'Exchange edge blocking' => [550, '5.4.1 Recipient address rejected: Access denied. [x.outlook.com]', true];
        yield 'no enhanced code' => [550, 'No such user here', true];
        yield 'no enhanced code, unknown' => [550, 'User unknown', true];
        yield 'no enhanced code, not exist' => [550, "Mailbox doesn't exist", true];
        yield 'IP blocked' => [550, '5.7.1 Service unavailable, client host blocked using Spamhaus', false];
        yield 'IP blocked, no enhanced code' => [550, 'Blocked, see https://example.com', false];
        yield 'ambiguous RFC text' => [550, 'Requested action not taken: mailbox unavailable', false];
        yield 'relay denied' => [554, '5.7.1 Relay access denied', false];
        yield 'temporary' => [450, '4.1.1 User unknown', false];
        yield 'accepted' => [250, '2.1.5 OK', false];
    }

    public function testRecognizesMailboxFull(): void
    {
        $this->assertTrue((new SmtpReply(452, '4.2.2 Over quota'))->isMailboxFull());
        $this->assertTrue((new SmtpReply(552, '5.2.2 Mailbox full'))->isMailboxFull());
        $this->assertFalse((new SmtpReply(452, '4.5.3 Too many recipients'))->isMailboxFull());
    }

    public function testAcceptsRecipientExcludesCannotVerify(): void
    {
        $this->assertTrue((new SmtpReply(250))->acceptsRecipient());
        $this->assertTrue((new SmtpReply(251))->acceptsRecipient());
        $this->assertFalse((new SmtpReply(252))->acceptsRecipient());
    }

    /**
     * @param list<string> $lines
     */
    private function read(array $lines): SmtpReply
    {
        $scriptedSmtpServer = new ScriptedSmtpServer([$lines]);
        $scriptedSmtpServer->connect('192.0.2.1', 25, 1.0);

        return SmtpReply::readFrom($scriptedSmtpServer);
    }
}
