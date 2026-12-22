<?php

declare(strict_types=1);

namespace EmailValidator\Tests;

use EmailValidator\Dto\EmailValidationResult;
use EmailValidator\Enum\EmailError;
use EmailValidator\Enum\MailboxStatus;
use EmailValidator\Service\EmailValidator;
use EmailValidator\Service\SmtpMailboxProber;
use EmailValidator\Tests\Support\DnsStub;
use EmailValidator\Tests\Support\ScriptedSmtpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmtpMailboxProberTest extends TestCase
{
    private const array READY = ['220 mx ESMTP', '250-mx', '250 SIZE', '250 OK'];

    private const string UNKNOWN_USER = '550 5.1.1 User unknown';

    #[\Override]
    protected function setUp(): void
    {
        DnsStub::fake([
            'mx1.example.com.' => [DNS_A => [['ip' => '8.8.8.8']], DNS_AAAA => [['ipv6' => '2a00:1450:4001::1']]],
            'mx2.example.com.' => [DNS_A => [['ip' => '8.8.4.4']]],
            'mx3.example.com.' => [DNS_A => [['ip' => '1.1.1.1']]],
            'internal.example.com.' => [DNS_A => [['ip' => '8.8.8.8'], ['ip' => '10.0.0.1']]],
            'broken.example.com.' => [DNS_A => false],
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        DnsStub::reset();
    }

    public function testExistsWhenOnlyTheRealRecipientIsAccepted(): void
    {
        $server = new ScriptedSmtpServer([[...self::READY, '250 2.1.5 OK', '250 OK', '250 OK', self::UNKNOWN_USER]]);

        $result = $this->prober($server)->probe($this->valid());

        $this->assertSame(MailboxStatus::EXISTS, $result->getStatus());
        $this->assertSame('mx1.example.com', $result->getMxHost());
        $this->assertSame(250, $result->getSmtpCode());
        $this->assertSame('2.1.5 OK', $result->getSmtpMessage());
        $this->assertSame(['8.8.8.8|25|15.0'], $server->connections);
        $this->assertSame(1, $server->closed);
        $this->assertCount(7, $server->commands);
        $this->assertSame(
            ['EHLO probe.example.net', 'MAIL FROM:<>', 'RCPT TO:<mario@example.com>', 'RSET', 'MAIL FROM:<>'],
            array_slice($server->commands, 0, 5),
        );
        $this->assertMatchesRegularExpression('/^RCPT TO:<x[0-9a-f]{20}@example\.com>$/D', $server->commands[5]);
        $this->assertSame('QUIT', $server->commands[6]);
    }

    /**
     * @param list<string> $replies risposte successive a MAIL FROM
     */
    #[DataProvider('outcomes')]
    public function testOutcome(array $replies, MailboxStatus $mailboxStatus, ?int $code): void
    {
        $server = new ScriptedSmtpServer([[...self::READY, ...$replies]]);

        $result = $this->prober($server)->probe($this->valid());

        $this->assertSame($mailboxStatus, $result->getStatus());
        $this->assertSame($code, $result->getSmtpCode());
        // Una risposta sul destinatario è conclusiva: niente secondo host
        $this->assertCount(1, $server->connections);
    }

    /**
     * @return iterable<string, array{list<string>, MailboxStatus, ?int}>
     */
    public static function outcomes(): iterable
    {
        yield 'unknown user' => [[self::UNKNOWN_USER], MailboxStatus::NOT_FOUND, 550];
        yield 'mailbox full' => [['452 4.2.2 Over quota'], MailboxStatus::EXISTS, 452];
        yield 'greylisting' => [['451 4.7.1 Try again later'], MailboxStatus::UNKNOWN, 451];
        yield 'blocked' => [['550 5.7.1 Blocked'], MailboxStatus::UNKNOWN, 550];
        yield 'connection lost' => [[], MailboxStatus::UNKNOWN, null];
        yield 'catch-all' => [['250 OK', '250 OK', '250 OK', '250 OK'], MailboxStatus::CATCH_ALL, 250];
        yield 'RSET refused' => [['250 OK', '421 Bye'], MailboxStatus::UNKNOWN, 421];
        yield 'second MAIL refused' => [['250 OK', '250 OK', '451 Slow down'], MailboxStatus::UNKNOWN, 451];
        yield 'catch-all check blocked' => [['250 OK', '250 OK', '250 OK', '550 5.7.1 Blocked'], MailboxStatus::UNKNOWN, 550];
    }

    /**
     * Pipeline completa (validate() + probe()) su una casella inesistente di un
     * dominio reale: DNS e server sono simulati, "No such recipient here" è la
     * risposta effettiva del suo MX, priva di enhanced status code.
     *
     * @param list<string> $replies risposte successive a MAIL FROM
     */
    #[DataProvider('nonExistentMailboxReplies')]
    public function testNonExistentMailboxOfARealDomain(array $replies, MailboxStatus $mailboxStatus, bool $temporary): void
    {
        DnsStub::fake([
            'spinfo.it.' => [DNS_MX => [['target' => 'mailserver14.vhosting-it.com', 'pri' => 10]]],
            'mailserver14.vhosting-it.com.' => [DNS_A => [['ip' => '8.8.8.8']]],
        ]);
        $server = new ScriptedSmtpServer([[...self::READY, ...$replies]]);

        $validation = (new EmailValidator())->validate('testfakemail@spinfo.it');
        $result = $this->prober($server)->probe($validation);

        // Sintassi e MX sono corretti: solo il probe può scoprire che non esiste
        $this->assertTrue($validation->isValid());
        $this->assertSame($mailboxStatus, $result->getStatus());
        $this->assertSame('mailserver14.vhosting-it.com', $result->getMxHost());
        $this->assertSame($temporary, $result->isTemporaryFailure());
        $this->assertContains('RCPT TO:<testfakemail@spinfo.it>', $server->commands);
        $this->assertNotContains('DATA', $server->commands);
    }

    /**
     * @return iterable<string, array{list<string>, MailboxStatus, bool}>
     */
    public static function nonExistentMailboxReplies(): iterable
    {
        yield 'server rejects the recipient' => [['550 No such recipient here'], MailboxStatus::NOT_FOUND, false];
        yield 'greylisting hides the answer' => [['451 Greylisted, try again later'], MailboxStatus::UNKNOWN, true];
        yield 'our IP is blocked' => [['550 Your IP is blacklisted'], MailboxStatus::UNKNOWN, false];
        yield 'domain becomes catch-all' => [['250 OK', '250 OK', '250 OK', '250 OK'], MailboxStatus::CATCH_ALL, false];
    }

    public function testFallsBackToHeloAndUsesConfiguredSender(): void
    {
        $server = new ScriptedSmtpServer([['220 mx', '502 Not implemented', '250 mx', '250 OK', self::UNKNOWN_USER]]);

        $result = $this->prober($server, mailFrom: 'verify@example.net')->probe($this->valid());

        $this->assertSame(MailboxStatus::NOT_FOUND, $result->getStatus());
        $this->assertSame(
            ['EHLO probe.example.net', 'HELO probe.example.net', 'MAIL FROM:<verify@example.net>'],
            array_slice($server->commands, 0, 3),
        );
    }

    public function testTriesNextHostWhenTheFirstIsUnusable(): void
    {
        $server = new ScriptedSmtpServer([['554 No service'], [...self::READY, self::UNKNOWN_USER]]);

        $result = $this->prober($server)->probe($this->valid('mx1.example.com', 'mx2.example.com'));

        $this->assertSame(MailboxStatus::NOT_FOUND, $result->getStatus());
        $this->assertSame('mx2.example.com', $result->getMxHost());
        $this->assertSame(2, $server->closed);
    }

    public function testStopsAtMaxHostsAndReportsTheLastReply(): void
    {
        $server = new ScriptedSmtpServer([['220 mx', '421 Busy'], null, self::READY]);

        $result = $this->prober($server)->probe($this->valid('mx1.example.com', 'mx2.example.com', 'mx3.example.com'));

        $this->assertSame(MailboxStatus::UNKNOWN, $result->getStatus());
        $this->assertSame('mx1.example.com', $result->getMxHost());
        $this->assertTrue($result->isTemporaryFailure());
        $this->assertCount(2, $server->connections);
    }

    public function testUnknownWhenCommandsCannotBeSent(): void
    {
        $server = new ScriptedSmtpServer([self::READY], writable: false);

        $result = $this->prober($server)->probe($this->valid());

        $this->assertSame(MailboxStatus::UNKNOWN, $result->getStatus());
        $this->assertNull($result->getSmtpCode());
        $this->assertSame(1, $server->closed);
    }

    #[DataProvider('unsafeHosts')]
    public function testNeverConnectsToUnsafeHosts(string $host): void
    {
        $server = new ScriptedSmtpServer([self::READY]);

        $result = $this->prober($server)->probe($this->valid($host));

        $this->assertSame(MailboxStatus::UNKNOWN, $result->getStatus());
        $this->assertNull($result->getMxHost());
        $this->assertSame([], $server->connections);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeHosts(): iterable
    {
        yield 'one private address' => ['internal.example.com'];
        yield 'DNS failure' => ['broken.example.com'];
        yield 'no address' => ['missing.example.com'];
    }

    #[DataProvider('unusableResults')]
    public function testRejectsAddressesThatWereNotValidated(EmailValidationResult $emailValidationResult): void
    {
        $smtpMailboxProber = $this->prober(new ScriptedSmtpServer([]));

        $this->expectException(\InvalidArgumentException::class);
        $smtpMailboxProber->probe($emailValidationResult);
    }

    /**
     * @return iterable<string, array{EmailValidationResult}>
     */
    public static function unusableResults(): iterable
    {
        yield 'failed validation' => [EmailValidationResult::fail('x', EmailError::INVALID_SYNTAX)];
        yield 'command injection' => [EmailValidationResult::ok("a>\r\nDATA\r\n@example.com", ['mx1.example.com'])];
        yield 'trailing newline' => [EmailValidationResult::ok("a@example.com\n", ['mx1.example.com'])];
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfiguration(string $heloHost, string $mailFrom, float $timeout, int $maxHosts): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SmtpMailboxProber($heloHost, $mailFrom, $timeout, $maxHosts);
    }

    /**
     * @return iterable<string, array{string, string, float, int}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'single label HELO' => ['localhost', '', 15.0, 2];
        yield 'HELO injection' => ["probe.example.net\r\nDATA", '', 15.0, 2];
        yield 'invalid sender' => ['probe.example.net', 'a@b>x', 15.0, 2];
        yield 'zero timeout' => ['probe.example.net', '', 0.0, 2];
        yield 'infinite timeout' => ['probe.example.net', '', INF, 2];
        yield 'no hosts' => ['probe.example.net', '', 15.0, 0];
    }

    private function prober(ScriptedSmtpServer $scriptedSmtpServer, string $mailFrom = ''): SmtpMailboxProber
    {
        return new SmtpMailboxProber('probe.example.net', $mailFrom, smtpTransport: $scriptedSmtpServer);
    }

    private function valid(string ...$hosts): EmailValidationResult
    {
        return EmailValidationResult::ok('mario@example.com', [] === $hosts ? ['mx1.example.com'] : array_values($hosts));
    }
}
