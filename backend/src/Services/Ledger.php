<?php
/*
 * FICHIER : src\Services\Ledger.php
 * ROLE : applique les mouvements comptables internes de manière transactionnelle.
 * FONCTION : verrouille un compte, crédite ou débite son solde DECIMAL et inscrit
 *            automatiquement une ligne d'audit dans ledger_entries.
 * CONTRAINTE : l'appelant doit ouvrir une transaction PDO; debit() vérifie
 *              atomiquement que la somme disponible couvre le retrait demandé.
 */
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

final class Ledger
{
    /**
     * Crédite un compte et écrit le mouvement dans le registre comptable.
     * L'appelant doit avoir ouvert une transaction SQL.
     */
    public static function credit(PDO $pdo, int $accountId, string $amount, string $kind, string $reference, ?int $actorId): void
    {
        self::lockAccount($pdo, $accountId);
        $update = $pdo->prepare('UPDATE accounts SET balance = balance + :amount WHERE id = :id');
        $update->execute(array('amount' => $amount, 'id' => $accountId));
        self::insertEntry($pdo, $accountId, 'credit', $amount, $kind, $reference, $actorId);
    }

    /**
     * Débite un compte après vérification atomique du solde disponible.
     * SELECT FOR UPDATE empêche deux retraits concurrents de dépenser le même solde.
     */
    public static function debit(PDO $pdo, int $accountId, string $amount, string $kind, string $reference, ?int $actorId): void
    {
        self::lockAccount($pdo, $accountId);
        $update = $pdo->prepare(
            'UPDATE accounts SET balance = balance - :amount WHERE id = :id AND balance >= :minimum'
        );
        $update->execute(array('amount' => $amount, 'id' => $accountId, 'minimum' => $amount));
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Solde insuffisant pour cette opération.');
        }
        self::insertEntry($pdo, $accountId, 'debit', $amount, $kind, $reference, $actorId);
    }

    /** Verrouille le compte pendant la transaction afin de préserver l'ordre comptable. */
    private static function lockAccount(PDO $pdo, int $accountId): void
    {
        $statement = $pdo->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE');
        $statement->execute(array('id' => $accountId));
        if (!$statement->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Compte financier introuvable.');
        }
    }

    /** Crée la ligne de registre associée à un crédit ou un débit. */
    private static function insertEntry(
        PDO $pdo,
        int $accountId,
        string $direction,
        string $amount,
        string $kind,
        string $reference,
        ?int $actorId
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO ledger_entries
             (account_id, direction, amount, transaction_type, reference_type, reference_id, actor_id)
             VALUES (:account_id, :direction, :amount, :transaction_type, :reference_type, :reference_id, :actor_id)'
        );
        $statement->execute(array(
            'account_id' => $accountId,
            'direction' => $direction,
            'amount' => $amount,
            'transaction_type' => $kind,
            'reference_type' => 'operation',
            'reference_id' => $reference,
            'actor_id' => $actorId,
        ));
    }
}
