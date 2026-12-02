<?php

namespace App\Services\ConfrontoPrezzi;

/**
 * Una fonte usata o tentata (file CSV fonti: fonte;gruppo;tipi;url;costo;stato;account;note).
 * stato: letta, account, bloccata, pagamento, nessun_dato. tipi: elenco separato da virgole dei tipi di voce che coprirebbe.
 */
final class Fonte
{
    public const STATI = [
        'letta' => 'letta',
        'account' => 'da provare con account',
        'bloccata' => 'bloccata o vietata: non letta',
        'pagamento' => 'a pagamento: non usata',
        'nessun_dato' => 'letta, nessun dato utile',
    ];

    /** @param list<string> $tipi */
    public function __construct(
        public readonly string $nome,
        public readonly string $gruppo,
        public readonly array $tipi,
        public readonly ?string $url,
        public readonly ?string $costo,
        public readonly string $stato,
        public readonly ?string $account,
        public readonly ?string $note,
    ) {}

    /** @param array<string, string> $campi */
    public static function daCsv(array $campi): self
    {
        $vuoto = fn (string $c) => trim($campi[$c] ?? '') === '' ? null : trim($campi[$c]);
        $stato = trim($campi['stato'] ?? 'letta');

        return new self(
            nome: trim($campi['fonte'] ?? ''),
            gruppo: trim($campi['gruppo'] ?? ''),
            tipi: array_values(array_filter(array_map('trim', explode(',', $campi['tipi'] ?? '')))),
            url: $vuoto('url'),
            costo: $vuoto('costo'),
            stato: array_key_exists($stato, self::STATI) ? $stato : 'letta',
            account: $vuoto('account'),
            note: $vuoto('note'),
        );
    }

    public function esito(): string
    {
        return self::STATI[$this->stato];
    }

    public function copre(string $tipo): bool
    {
        return in_array($tipo, $this->tipi, true);
    }
}
