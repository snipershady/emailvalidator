<?php

declare(strict_types=1);

namespace EmailValidator\Smtp;

/**
 * Risposta di un server SMTP e sua interpretazione. Nel dubbio nessun metodo
 * di classificazione restituisce true: un 550 può significare "casella
 * inesistente" ma anche "il tuo IP è bloccato" (RFC 5321 §4.2.3).
 *
 * @internal
 */
final readonly class SmtpReply
{
    private const int MAX_LINES = 100;

    private const int MAX_TEXT_LENGTH = 1000;

    // Enhanced status code (RFC 3463) che identificano un destinatario
    // inesistente; 5.1.10 è usato da Exchange Online
    private const array UNKNOWN_RECIPIENT_CODES = ['5.1.1', '5.1.10'];

    private const string UNKNOWN_RECIPIENT_REGEX =
        '/\b(?:(?:no such|unknown|invalid) (?:user|recipient|mailbox)'
        . '|(?:user|recipient|mailbox) (?:is )?(?:unknown|not found|does(?: not|n\'t) exist))\b/i';

    // Exchange Online risponde così ai destinatari assenti dalla directory
    // (Directory-Based Edge Blocking)
    private const string EDGE_BLOCKING_REGEX = '/^5\.4\.1 Recipient address rejected: Access denied/i';

    /**
     * @param int $code codice SMTP, 0 se il server non ha risposto in modo valido
     */
    public function __construct(public int $code, public string $text = '')
    {
    }

    /** Legge una risposta, anche su più righe ("250-..." fino a "250 ...") */
    public static function readFrom(SmtpConnection $smtpConnection): self
    {
        $texts = [];

        for ($i = 0; $i < self::MAX_LINES; ++$i) {
            $line = $smtpConnection->readLine();

            if (null === $line || 1 !== preg_match('/^([2-5]\d\d)(?:([ -])(.*))?$/Ds', $line, $matches)) {
                return new self(0);
            }

            $texts[] = $matches[3] ?? '';

            if ('-' !== ($matches[2] ?? ' ')) {
                return new self((int) $matches[1], self::clean(implode(' ', $texts)));
            }
        }

        return new self(0);
    }

    public function isPermanentFailure(): bool
    {
        return $this->code >= 500;
    }

    /** 252 ("non posso verificare") è escluso di proposito */
    public function acceptsRecipient(): bool
    {
        return 250 === $this->code || 251 === $this->code;
    }

    /** Casella piena (X.2.2): non riceve posta in questo momento, ma esiste */
    public function isMailboxFull(): bool
    {
        return $this->code >= 400 && 1 === preg_match('/^[45]\.2\.2\b/', $this->text);
    }

    public function isUnknownRecipient(): bool
    {
        if (!$this->isPermanentFailure()) {
            return false;
        }

        if (1 === preg_match('/^\d\.\d{1,3}\.\d{1,3}\b/', $this->text, $matches)) {
            return in_array($matches[0], self::UNKNOWN_RECIPIENT_CODES, strict: true)
                || 1 === preg_match(self::EDGE_BLOCKING_REGEX, $this->text);
        }

        return 1 === preg_match(self::UNKNOWN_RECIPIENT_REGEX, $this->text);
    }

    private static function clean(string $text): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $text), 0, self::MAX_TEXT_LENGTH);
    }
}
