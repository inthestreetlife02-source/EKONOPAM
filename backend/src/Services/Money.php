<?php
/*
 * FICHIER : src\Services\Money.php
 * ROLE : fournit les operations fiables sur les montants monetaires decimaux.
 * FONCTION : normalize une saisie en valeur positive a deux decimales et compare
 *            deux chaines decimales sans utiliser de nombres flottants.
 * UTILISATION : les controleurs appellent normalize() avant les ecritures SQL,
 *               puis compare() pour les controles simples de montant ou de solde.
 */
declare(strict_types=1);

namespace App\Services;

final class Money
{
    /**
     * Valide puis normalise un montant en chaîne décimale à deux chiffres.
     * Cette méthode évite les erreurs de précision des nombres flottants.
     */
    public static function normalize($value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        $amount = trim((string) $value);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/', $amount)) {
            return null;
        }

        $parts = explode('.', $amount, 2);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($parts[1] ?? '', 2, '0');
        $normalized = $whole . '.' . $fraction;

        return self::compare($normalized, '0.00') > 0 ? $normalized : null;
    }

    /**
     * Compare deux montants positifs déjà validés sans conversion en float.
     * Renvoie -1, 0 ou 1.
     */
    public static function compare(string $left, string $right): int
    {
        $leftParts = explode('.', $left, 2);
        $rightParts = explode('.', $right, 2);
        $leftWhole = ltrim($leftParts[0], '0');
        $rightWhole = ltrim($rightParts[0], '0');
        $leftWhole = $leftWhole === '' ? '0' : $leftWhole;
        $rightWhole = $rightWhole === '' ? '0' : $rightWhole;

        if (strlen($leftWhole) !== strlen($rightWhole)) {
            return strlen($leftWhole) < strlen($rightWhole) ? -1 : 1;
        }
        $wholeComparison = strcmp($leftWhole, $rightWhole);
        if ($wholeComparison !== 0) {
            return $wholeComparison < 0 ? -1 : 1;
        }

        $leftFraction = str_pad($leftParts[1] ?? '', 2, '0');
        $rightFraction = str_pad($rightParts[1] ?? '', 2, '0');
        $fractionComparison = strcmp($leftFraction, $rightFraction);
        return $fractionComparison === 0 ? 0 : ($fractionComparison < 0 ? -1 : 1);
    }
}
