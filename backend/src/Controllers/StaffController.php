<?php
/*
 * FICHIER : src\Controllers\StaffController.php
 * ROLE : gere les files d'attente et les decisions du personnel habilité.
 * FONCTION : affiche les dépôts, retraits, demandes de prêt, vérifications KYC
 *            et tickets selon le rôle, puis approuve ou refuse chaque élément.
 * INTEGRITE : les transactions MySQL verrouillent les demandes et comptes afin
 *            d'éviter les doubles decisions; Ledger centralise les mouvements financiers.
 */
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Security\Auth;
use App\Services\Audit;
use App\Services\Ledger;
use App\Services\Money;
use PDO;
use Throwable;

final class StaffController
{
    private const FINANCE_ROLES = array('super_admin', 'finance_admin');
    private const KYC_ROLES = array('super_admin', 'verification_admin');
    private const SUPPORT_ROLES = array('super_admin', 'support_agent');

    /** Affiche la file d'attente correspondant au rôle et au filtre choisi. */
    public function queue(Request $request): void
    {
        $user = Auth::user($request);
        $type = (string) $request->query('type', 'deposits');
        $pdo = Database::connection();

        if (in_array($user['role'], self::FINANCE_ROLES, true)
            && in_array($type, array('deposits', 'withdrawals', 'loans'), true)) {
            $table = $type === 'loans' ? 'loan_applications' : $type;
            $rows = $pdo->query("SELECT * FROM {$table} WHERE status = 'pending' ORDER BY id ASC LIMIT 100")
                ->fetchAll(PDO::FETCH_ASSOC);
            Response::json(array('type' => $type, 'items' => $rows));
        }

        if (in_array($user['role'], self::KYC_ROLES, true) && $type === 'kyc') {
            $rows = $pdo->query(
                "SELECT k.id, k.user_id, u.full_name, k.document_type, k.mime_type, k.status, k.created_at
                 FROM kyc_documents k JOIN users u ON u.id = k.user_id
                 WHERE k.status = 'pending' ORDER BY k.id ASC LIMIT 100"
            )->fetchAll(PDO::FETCH_ASSOC);
            Response::json(array('type' => $type, 'items' => $rows));
        }

        if (in_array($user['role'], self::SUPPORT_ROLES, true) && $type === 'tickets') {
            $rows = $pdo->query(
                "SELECT t.id, t.user_id, u.full_name, t.subject, t.message, t.status, t.created_at
                 FROM support_tickets t JOIN users u ON u.id = t.user_id
                 WHERE t.status IN ('open', 'in_progress') ORDER BY t.id ASC LIMIT 100"
            )->fetchAll(PDO::FETCH_ASSOC);
            Response::json(array('type' => $type, 'items' => $rows));
        }

        Response::json(array('error' => 'Cette file ne fait pas partie des habilitations de votre rôle.'), 403);
    }

    /** Approuve ou refuse un dépôt et ne crédite le compte qu'une seule fois. */
    public function decideDeposit(Request $request, array $params): void
    {
        $actor = Auth::requireRole($request, self::FINANCE_ROLES);
        $this->decision($request, $params, 'deposits', 'deposit', $actor, function ($pdo, $row, $decision, $id) use ($actor) {
            if ($decision === 'approved') {
                Ledger::credit($pdo, (int) $row['account_id'], (string) $row['amount'], 'deposit', (string) $id, (int) $actor['id']);
            }
        });
    }

    /** Approuve ou refuse un retrait; un solde insuffisant annule toute la décision. */
    public function decideWithdrawal(Request $request, array $params): void
    {
        $actor = Auth::requireRole($request, self::FINANCE_ROLES);
        $this->decision($request, $params, 'withdrawals', 'withdrawal', $actor, function ($pdo, $row, $decision, $id) use ($actor) {
            if ($decision === 'approved') {
                Ledger::debit($pdo, (int) $row['account_id'], (string) $row['amount'], 'withdrawal', (string) $id, (int) $actor['id']);
            }
        });
    }

    /** Approuve un prêt puis crédite le compte, ou enregistre un refus motivé. */
    public function decideLoan(Request $request, array $params): void
    {
        $actor = Auth::requireRole($request, self::FINANCE_ROLES);
        $decision = (string) $request->input('decision', '');
        $note = trim((string) $request->input('note', ''));
        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare('SELECT * FROM loan_applications WHERE id = :id FOR UPDATE');
            $statement->execute(array('id' => (int) $params['id']));
            $loan = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$loan || $loan['status'] !== 'pending') {
                $pdo->rollBack();
                Response::json(array('error' => 'Demande introuvable ou déjà traitée.'), 409);
            }
            if (!in_array($decision, array('approved', 'rejected'), true)) {
                $pdo->rollBack();
                Response::json(array('error' => 'La décision doit être approved ou rejected.'), 422);
            }

            if ($decision === 'approved') {
                $amount = $loan['requested_amount'];
                if ($request->input('approved_amount') !== null) {
                    $amount = Money::normalize($request->input('approved_amount'));
                    if ($amount === null || Money::compare($amount, (string) $loan['requested_amount']) > 0) {
                        $pdo->rollBack();
                        Response::json(array('error' => 'Montant approuvé invalide ou supérieur à la demande.'), 422);
                    }
                }
                Ledger::credit($pdo, (int) $loan['account_id'], $amount, 'loan_disbursement', (string) $loan['id'], (int) $actor['id']);
                $update = $pdo->prepare(
                    "UPDATE loan_applications SET status = 'approved', approved_amount = :amount,
                     review_note = :note, reviewed_by = :reviewed_by, reviewed_at = NOW() WHERE id = :id"
                );
                $update->execute(array(
                    'amount' => $amount, 'note' => $note ?: null,
                    'reviewed_by' => $actor['id'], 'id' => $loan['id'],
                ));
                $remaining = $pdo->prepare('UPDATE loan_applications SET remaining_balance = :amount WHERE id = :id');
                $remaining->execute(array('amount' => $amount, 'id' => $loan['id']));
            } else {
                $this->updateDecision($pdo, 'loan_applications', (int) $loan['id'], 'rejected', $note, (int) $actor['id']);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception->getMessage() === 'Solde insuffisant pour cette opération.') {
                Response::json(array('error' => $exception->getMessage()), 422);
            }
            throw $exception;
        }
        Audit::record((int) $actor['id'], 'loan.' . $decision, 'loan_application', (int) $params['id']);
        Response::json(array('id' => (int) $params['id'], 'status' => $decision));
    }

    /** Valide ou refuse une pièce justificative KYC. */
    public function decideKyc(Request $request, array $params): void
    {
        $actor = Auth::requireRole($request, self::KYC_ROLES);
        $decision = (string) $request->input('decision', '');
        $note = trim((string) $request->input('note', ''));
        if (!in_array($decision, array('verified', 'rejected'), true)) {
            Response::json(array('error' => 'La décision doit être verified ou rejected.'), 422);
        }
        $statement = Database::connection()->prepare(
            "UPDATE kyc_documents SET status = :status, review_note = :note,
             reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        );
        $statement->execute(array(
            'status' => $decision, 'note' => $note ?: null,
            'reviewed_by' => $actor['id'], 'id' => (int) $params['id'],
        ));
        if ($statement->rowCount() !== 1) {
            Response::json(array('error' => 'Document introuvable ou déjà traité.'), 409);
        }
        Audit::record((int) $actor['id'], 'kyc.' . $decision, 'kyc_document', (int) $params['id']);
        Response::json(array('id' => (int) $params['id'], 'status' => $decision));
    }

    /** Télécharge une pièce KYC après authentification et contrôle du rôle habilité. */
    public function downloadKycDocument(Request $request, array $params): void
    {
        Auth::requireRole($request, self::KYC_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT storage_name, mime_type FROM kyc_documents WHERE id = :id LIMIT 1'
        );
        $statement->execute(array('id' => (int) $params['id']));
        $document = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$document) {
            Response::json(array('error' => 'Document introuvable.'), 404);
        }

        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'kyc' . DIRECTORY_SEPARATOR . basename($document['storage_name']);
        if (!is_file($path)) {
            Response::json(array('error' => 'Le fichier KYC est introuvable dans le stockage privé.'), 404);
        }

        header('Content-Type: ' . $document['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="kyc-' . (int) $params['id'] . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    /** Répond à un ticket et le passe à l'état résolu. */
    public function replyToTicket(Request $request, array $params): void
    {
        $actor = Auth::requireRole($request, self::SUPPORT_ROLES);
        $reply = trim((string) $request->input('reply', ''));
        if ($reply === '' || strlen($reply) > 5000) {
            Response::json(array('error' => 'Une réponse de 1 à 5000 caractères est requise.'), 422);
        }
        $statement = Database::connection()->prepare(
            "UPDATE support_tickets SET staff_reply = :reply, status = 'resolved',
             assigned_to = :assigned_to, updated_at = NOW()
             WHERE id = :id AND status IN ('open', 'in_progress')"
        );
        $statement->execute(array(
            'reply' => $reply, 'assigned_to' => $actor['id'], 'id' => (int) $params['id'],
        ));
        if ($statement->rowCount() !== 1) {
            Response::json(array('error' => 'Ticket introuvable ou déjà résolu.'), 409);
        }
        Audit::record((int) $actor['id'], 'support.ticket_replied', 'support_ticket', (int) $params['id']);
        Response::json(array('id' => (int) $params['id'], 'status' => 'resolved'));
    }

    /**
     * Applique une décision à une demande financière en verrouillant sa ligne pour
     * empêcher les validations concurrentes ou les doubles crédits/débits.
     */
    private function decision(
        Request $request,
        array $params,
        string $table,
        string $kind,
        array $actor,
        callable $beforeUpdate
    ): void {
        $decision = (string) $request->input('decision', '');
        $note = trim((string) $request->input('note', ''));
        if (!in_array($decision, array('approved', 'rejected'), true)) {
            Response::json(array('error' => 'La décision doit être approved ou rejected.'), 422);
        }

        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id FOR UPDATE");
            $statement->execute(array('id' => (int) $params['id']));
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'pending') {
                $pdo->rollBack();
                Response::json(array('error' => 'Demande introuvable ou déjà traitée.'), 409);
            }

            $beforeUpdate($pdo, $row, $decision, (int) $params['id']);
            $this->updateDecision($pdo, $table, (int) $params['id'], $decision, $note, (int) $actor['id']);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception->getMessage() === 'Solde insuffisant pour cette opération.') {
                Response::json(array('error' => $exception->getMessage()), 422);
            }
            throw $exception;
        }

        Audit::record((int) $actor['id'], $kind . '.' . $decision, $kind, (int) $params['id']);
        Response::json(array('id' => (int) $params['id'], 'status' => $decision));
    }

    /** Modifie un état après validation de la demande et conserve le motif. */
    private function updateDecision(PDO $pdo, string $table, int $id, string $decision, string $note, int $actorId): void
    {
        $statement = $pdo->prepare(
            "UPDATE {$table} SET status = :status, review_note = :note,
             reviewed_by = :reviewed_by, reviewed_at = NOW() WHERE id = :id AND status = 'pending'"
        );
        $statement->execute(array(
            'status' => $decision, 'note' => $note ?: null, 'reviewed_by' => $actorId, 'id' => $id,
        ));
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('La demande a été modifiée par une autre opération.');
        }
    }

}
