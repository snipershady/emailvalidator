<?php

declare(strict_types=1);

namespace EmailValidator\Service;

use EmailValidator\Dto\EmailValidationResult;
use EmailValidator\Dto\MailboxProbeResult;

/**
 * Verifica se la casella di un indirizzo già validato esiste. Componente
 * opzionale: {@see EmailValidator} non lo usa mai.
 */
interface MailboxProber
{
    /**
     * @param EmailValidationResult $emailValidationResult esito positivo di {@see EmailValidator::validate()}
     *
     * @throws \InvalidArgumentException se l'esito non è valido
     */
    public function probe(EmailValidationResult $emailValidationResult): MailboxProbeResult;
}
