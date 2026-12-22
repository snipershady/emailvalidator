<?php

declare(strict_types=1);

namespace EmailValidator\Enum;

/**
 * Esito della verifica di una casella. Non è un booleano perché molti server
 * non permettono di stabilirlo: solo {@see self::NOT_FOUND} è un motivo per
 * scartare un indirizzo.
 */
enum MailboxStatus: string
{
    /** Il server accetta questo destinatario e ne rifiuta uno inesistente */
    case EXISTS = 'Mailbox exists';
    /** Il server dichiara esplicitamente che il destinatario non esiste */
    case NOT_FOUND = 'Mailbox does not exist';
    /** Il server accetta qualunque destinatario: la risposta non prova nulla */
    case CATCH_ALL = 'Domain accepts any recipient';
    /** Nessuna conclusione: server irraggiungibile, greylisting, blocco, ... */
    case UNKNOWN = 'Mailbox could not be verified';
}
