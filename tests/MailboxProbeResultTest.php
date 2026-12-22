<?php

declare(strict_types=1);

namespace EmailValidator\Tests;

use EmailValidator\Dto\MailboxProbeResult;
use EmailValidator\Enum\MailboxStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailboxProbeResultTest extends TestCase
{
    #[DataProvider('temporaryFailures')]
    public function testIsTemporaryFailure(MailboxStatus $mailboxStatus, ?int $code, bool $expected): void
    {
        $this->assertSame($expected, (new MailboxProbeResult($mailboxStatus, smtpCode: $code))->isTemporaryFailure());
    }

    /**
     * @return iterable<string, array{MailboxStatus, ?int, bool}>
     */
    public static function temporaryFailures(): iterable
    {
        yield 'greylisting' => [MailboxStatus::UNKNOWN, 451, true];
        yield 'permanent block' => [MailboxStatus::UNKNOWN, 550, false];
        yield 'cannot verify' => [MailboxStatus::UNKNOWN, 252, false];
        yield 'no reply' => [MailboxStatus::UNKNOWN, null, false];
        yield 'mailbox full' => [MailboxStatus::EXISTS, 452, false];
    }
}
