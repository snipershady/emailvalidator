# Integrare snipershady/emailvalidator in un progetto PHP

## Richiamo dall’AGENTS.md del progetto

Aggiungi questo paragrafo all’`AGENTS.md` del progetto che usa la libreria. Il percorso parte dalla radice del progetto e presuppone la directory Composer standard.

```markdown
Quando aggiungi o modifichi codice che valida indirizzi email con
`snipershady/emailvalidator`, leggi e applica le istruzioni in
`vendor/snipershady/emailvalidator/AGENTS_EMAILVALIDATOR.md`.
```

Se il progetto usa una directory `vendor` personalizzata, adatta il percorso. Se la versione installata non distribuisce questa guida, oppure se l’agente deve leggerla prima di `composer install`, copia il file in `docs/AGENTS_EMAILVALIDATOR.md`, richiamalo da lì e riallinealo alla versione della libreria a ogni aggiornamento.

## Installazione e versione

Dalla radice del progetto consumer esegui `composer require snipershady/emailvalidator`. Servono PHP ≥ 8.3 e le estensioni `filter`, `intl` e `mbstring`. Composer installa anche `snipershady/typeidentifier` (^2.0) e registra il namespace `EmailValidator\`. Usa l’autoloader già caricato dal framework oppure, in uno script nella radice del progetto, `require_once __DIR__ . '/vendor/autoload.php';`.

Gli esempi seguono il codice del repository. Controlla la versione installata con `composer show snipershady/emailvalidator`. Il changelog colloca tra le modifiche successive alla 1.0.2 la rimozione del parametro del costruttore `effectivePrimitiveTypeIdentifierService`, il nuovo default di `rejectNonPublicHosts` e i controlli sintattici nei metodi Gmail. Usa argomenti nominati per le opzioni e verifica i default nel codice della versione installata.

## Validazione nel flusso applicativo

Registra `EmailValidator\Service\EmailValidator` come servizio condiviso e iniettalo dove acquisisci l’indirizzo. Passa il valore ricevuto a `validate(mixed $input)`. La libreria elimina gli spazi esterni, preserva le maiuscole della parte locale e normalizza il dominio in minuscolo e, per i domini internazionalizzati, in punycode. Rifiuta gli indirizzi che richiederebbero la rimozione di caratteri illeciti. La parte locale supportata è ASCII in formato dot-atom.

Questo esempio per un gestore di registrazione restituisce l’indirizzo da salvare o una chiave che l’applicazione può tradurre.

```php
use EmailValidator\Enum\EmailError;
use EmailValidator\Service\EmailValidator;

function validaRegistrazione(EmailValidator $validator, mixed $input): array
{
    $result = $validator->validate($input);

    if ($result->isValid()) {
        return ['email' => $result->getSanitizedEmail()];
    }

    $error = $result->getError();
    if ($error === EmailError::DNS_FAILURE) {
        return ['errore' => 'email.riprova_piu_tardi'];
    }

    return ['errore' => 'email.' . $error->name];
}
```

`EmailValidator\Dto\EmailValidationResult` è immutabile. In caso di successo `getError()` vale `null` e `getMxHosts()` contiene i nomi degli host in ordine di priorità. In caso di errore `getSanitizedEmail()` vale `null` e la lista degli host è vuota. `getEmail()` può contenere input rifiutato, inclusi caratteri di controllo, oppure essere vuoto. Per mostrare il valore in HTML applica l’escaping del template. Il successo attesta la validità dell’indirizzo secondo i controlli configurati. Per verificare che l’utente controlli la casella serve una conferma via email.

| Casi di EmailError | Gestione nel progetto |
| --- | --- |
| `EMPTY_ADDRESS`, `INVALID_ENCODING`, `SANITIZE_ALTERED`, `TOO_LONG`, `INVALID_SYNTAX`, `INVALID_FORMAT` | Chiedi di correggere l’indirizzo. |
| `UNSAFE_LOCAL_PART`, `GMAIL_ALIAS` | Spiega la restrizione scelta dall’applicazione. |
| `NULL_MX` | Il dominio dichiara di non accettare posta. |
| `NO_MX_RECORD`, `NON_PUBLIC_MX_HOST` | Nessun host utilizzabile secondo la configurazione DNS adottata. |
| `DNS_FAILURE` | La risoluzione è fallita. Consenti un nuovo tentativo. |

## Configurazione del servizio

- `new EmailValidator()` esegue il controllo DNS dopo i controlli locali. Con `safeLocalPart: true` la parte locale ammette solo lettere ASCII, cifre e i caratteri `._+-`, con il trattino escluso in prima posizione. Con `rejectGmailAlias: true` gli alias Gmail vengono rifiutati. Entrambe le opzioni sono disattivate per default.
- Per regolare il DNS, inietta `EmailValidator\Service\DnsMxResolver` tramite il parametro `mxResolver`. Ad esempio, `new EmailValidator(mxResolver: new DnsMxResolver(allowImplicitMx: true, rejectNonPublicHosts: true))` abilita il fallback ai record A/AAAA del dominio in assenza di MX. Importa entrambe le classi da `EmailValidator\Service`. Il fallback è disattivato per default e un Null MX esplicito continua a produrre `NULL_MX`.
- Nel codice qui documentato `rejectNonPublicHosts` è attivo per default (in 1.0.2 era disattivato). Il resolver verifica A e AAAA per ciascun host e conserva solo quelli con almeno un indirizzo e con tutti gli indirizzi pubblici. Valuta `false` per server di posta interni su IP privati. Timeout e tentativi dipendono dal resolver di sistema. Se l’applicazione si connette agli host, applica i controlli sugli IP anche al momento della connessione, perché il DNS può cambiare.
- Per una chiave di deduplicazione Gmail calcola `$validator->canonicalGmailAddress($email)` dopo la validazione e conserva anche l’indirizzo da usare per la consegna. Per esempio, `Mario.Rossi+shop@googlemail.com` produce `mariorossi@gmail.com`. Il metodo restituisce `null` per domini diversi da Gmail, sintassi invalida o parte locale canonica vuota. `isGmailAlias(string $email): bool` rileva gli alias. Entrambi i metodi operano senza DNS.

## Verifica opzionale della casella

`EmailValidator\Service\SmtpMailboxProber` verifica via SMTP se la casella esiste, senza inviare messaggi. Usalo solo se il progetto lo richiede esplicitamente, in un job in coda e mai durante una richiesta web: `(new SmtpMailboxProber(heloHost: 'probe.example.net'))->probe($result)`, dove `$result` è una validazione riuscita (altrimenti lancia `\InvalidArgumentException`). Richiede la porta 25 in uscita e un IP dedicato con reverse DNS coerente, mai quello che invia la posta dell’applicazione. Non usarlo per bloccare le registrazioni né per verifiche in blocco, perché l’IP può finire in blacklist: per le registrazioni prevedi un’email di conferma.

Scarta l'indirizzo solo con `MailboxStatus::NOT_FOUND`. `CATCH_ALL` e `UNKNOWN` non sono errori dell'utente; se `isTemporaryFailure()` è `true` ripeti il job dopo qualche minuto. `getSmtpMessage()` è testo remoto non fidato. Dipendi dall'interfaccia `EmailValidator\Service\MailboxProber` e sostituiscila nei test.

## Test del progetto consumer

Inietta un’implementazione locale di `EmailValidator\Service\MxResolver` nei test. Il metodo riceve il dominio normalizzato e restituisce una lista di nomi host ordinati per priorità oppure un caso di `EmailError`. Per simulare l’assenza di MX restituisci `NO_MX_RECORD`: il validatore tratta ogni array restituito dal resolver come un successo, anche se vuoto.

```php
use EmailValidator\Enum\EmailError;
use EmailValidator\Service\EmailValidator;
use EmailValidator\Service\MxResolver;

$resolver = new class implements MxResolver {
    public function resolve(string $domain): array|EmailError
    {
        return match ($domain) {
            'example.org' => ['mx.example.org'],
            'retry.test' => EmailError::DNS_FAILURE,
            default => EmailError::NO_MX_RECORD,
        };
    }
};

$validator = new EmailValidator(mxResolver: $resolver);
assert($validator->validate(' Ada@EXAMPLE.ORG ')->getSanitizedEmail() === 'Ada@example.org');
assert($validator->validate('Ada@retry.test')->getError() === EmailError::DNS_FAILURE);
assert($validator->validate('Ada@absent.test')->getSanitizedEmail() === null);
```

Usa lo stesso resolver per verificare come il codice applicativo gestisce salvataggio, rifiuto e nuovo tentativo. Il doppio di test del repository della libreria appartiene al suo autoload di sviluppo. Mantieni quello del progetto consumer nella relativa suite.
