<?php

declare(strict_types=1);

/**
 * Reine Hilfsfunktionen für das Wiederfinden einer Wallbox nach einem Adresswechsel (mDNS/DNS-SD). Ohne Symcon-Aufrufe,
 * damit der Prüfstand sie einzeln prüfen kann.
 */
final class CHUB_Find
{
    /** TXT-Einträge der DNS-SD-Antwort („schlüssel=wert“) als Array; Schlüssel klein geschrieben. */
    public static function txt(array $records): array
    {
        $out = [];
        foreach ($records as $r) {
            $p = explode('=', (string)$r, 2);
            if (count($p) === 2) {
                $out[strtolower(trim($p[0]))] = trim($p[1]);
            }
        }
        return $out;
    }

    /** Seriennummer vergleichbar machen: ohne Leerraum, Nullbytes und führende Nullen, klein geschrieben. */
    public static function serial(string $s): string
    {
        return strtolower(ltrim(trim($s, " \t\r\n\0"), '0'));
    }

    /**
     * Adresse des Geräts mit dieser Seriennummer aus den Fundstellen [['txt'=>[...], 'address'=>string], ...];
     * null, wenn keine oder die Seriennummer leer ist.
     */
    public static function addressForSerial(array $candidates, string $serial): ?string
    {
        $want = self::serial($serial);
        if ($want === '') {
            return null;
        }
        foreach ($candidates as $c) {
            if (self::serial((string)($c['txt']['serial'] ?? '')) === $want && (string)($c['address'] ?? '') !== '') {
                return (string)$c['address'];
            }
        }
        return null;
    }
}
