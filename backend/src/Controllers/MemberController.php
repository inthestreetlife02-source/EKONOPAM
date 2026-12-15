<?php
/*
 * FICHIER : src\Controllers\MemberController.php
 * ROLE : expose les operations réservées aux comptes membres.
 * FONCTION : affiche les catalogues et le compte courant, soumet les dépôts,
 *            retraits, placements, prêts, remboursements, documents KYC et tickets.
 * SECURITE : chaque opération exige le rôle member et filtre les données selon
 *            l'identifiant de l'utilisateur authentifié afin d'éviter les accès croisés.
 * DEPENDANCES : Auth, Database, Money, Ledger, Audit et les ressources MySQL definies
 *               dans database/schema.sql.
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

final class MemberController
{
    private const MEMBER_ROLES = array('member');

    /** Retourne les produits d'investissement ouverts aux membres. */
    public function investmentProducts(Request $request): void
    {
        Auth::requireRole($request, self::MEMBER_ROLES);
        $rows = Database::connection()->query(
            "SELECT id, name, description, annual_rate, minimum_amount, term_months, risk_level
             FROM investment_products WHERE status = 'active' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        Response::json(array('products' => $rows));
    }

    /** Retourne les offres de prêt actuellement disponibles. */
    public function loanProducts(Request $request): void
    {
        Auth::requireRole($request, self::MEMBER_ROLES);
        $rows = Database::connection()->query(
            "SELECT id, name, description, annual_rate, minimum_amount, maximum_amount, term_months
             FROM loan_products WHERE status = 'active' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        Response::json(array('products' => $rows));
    }

    /** Affiche le compte, son solde et sa devise. */
    public function account(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT id, account_number, currency, balance, status, created_at
             FROM accounts WHERE user_id = :user_id LIMIT 1'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('account' => $statement->fetch(PDO::FETCH_ASSOC)));
    }

    /** Affiche les mouvements récents du compte du membre connecté seulement. */
    public function transactions(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $limit = min(100, max(1, (int) $request->query('limit', 30)));
        $statement = Database::connection()->prepare(
            'SELECT le.id, le.direction, le.amount, le.transaction_type, le.reference_id, le.created_at
             FROM ledger_entries le JOIN accounts a ON a.id = le.account_id
             WHERE a.user_id = :user_id ORDER BY le.id DESC LIMIT ' . $limit
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('transactions' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Soumet un dépôt en attente de vérification par l'administrateur financier. */
    public function requestDeposit(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $amount = $this->amount($request->input('amount'));
        $reference = trim((string) $request->input('payment_reference', ''));
        if ($amount === null || strlen($reference) < 4 || strlen($reference) > 120) {
            Response::json(array('error' => 'Montant positif et référence de paiement valide requis.'), 422);
        }

        $accountId = $this->accountId((int) $user['id']);
        $statement = Database::connection()->prepare(
            "INSERT INTO deposits (user_id, account_id, amount, payment_reference, status)
             VALUES (:user_id, :account_id, :amount, :payment_reference, 'pending')"
        );
        $statement->execute(array(
            'user_id' => $user['id'], 'account_id' => $accountId,
            'amount' => $amount, 'payment_reference' => $reference,
        ));
        $id = (int) Database::connection()->lastInsertId();
        Audit::record((int) $user['id'], 'deposit.requested', 'deposit', $id);
        Response::json(array('id' => $id, 'status' => 'pending'), 201);
    }

    /** Liste les demandes de dépôt du membre connecté. */
    public function myDeposits(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT id, amount, payment_reference, status, review_note, created_at, reviewed_at
             FROM deposits WHERE user_id = :user_id ORDER BY id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('deposits' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Soumet une demande de retrait; le débit n'a lieu qu'à l'approbation. */
    public function requestWithdrawal(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $amount = $this->amount($request->input('amount'));
        $destination = trim((string) $request->input('destination', ''));
        if ($amount === null || $destination === '' || strlen($destination) > 190) {
            Response::json(array('error' => 'Montant et destination de retrait valides requis.'), 422);
        }

        $statement = Database::connection()->prepare(
            "INSERT INTO withdrawals (user_id, account_id, amount, destination, status)
             VALUES (:user_id, :account_id, :amount, :destination, 'pending')"
        );
        $statement->execute(array(
            'user_id' => $user['id'], 'account_id' => $this->accountId((int) $user['id']),
            'amount' => $amount, 'destination' => $destination,
        ));
        $id = (int) Database::connection()->lastInsertId();
        Audit::record((int) $user['id'], 'withdrawal.requested', 'withdrawal', $id);
        Response::json(array('id' => $id, 'status' => 'pending'), 201);
    }

    /** Liste les demandes de retrait du membre connecté. */
    public function myWithdrawals(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT id, amount, destination, status, review_note, created_at, reviewed_at
             FROM withdrawals WHERE user_id = :user_id ORDER BY id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('withdrawals' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Investit une somme dans un produit actif en débitant le compte atomiquement. */
    public function invest(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $productId = filter_var($request->input('product_id'), FILTER_VALIDATE_INT);
        $amount = $this->amount($request->input('amount'));
        if (!$productId || $amount === null) {
            Response::json(array('error' => 'Produit et montant valide requis.'), 422);
        }

        $pdo = Database::connection();
        $product = $pdo->prepare(
            "SELECT id, minimum_amount, term_months FROM investment_products
             WHERE id = :id AND status = 'active' LIMIT 1"
        );
        $product->execute(array('id' => $productId));
        $plan = $product->fetch(PDO::FETCH_ASSOC);
        if (!$plan || Money::compare($amount, (string) $plan['minimum_amount']) < 0) {
            Response::json(array('error' => 'Produit indisponible ou montant sous le minimum.'), 422);
        }

        $accountId = $this->accountId((int) $user['id']);
        try {
            $pdo->beginTransaction();
            $insert = $pdo->prepare(
                "INSERT INTO investments (user_id, product_id, amount, start_date, maturity_date, status)
                 VALUES (:user_id, :product_id, :amount, CURDATE(),
                 DATE_ADD(CURDATE(), INTERVAL :term MONTH), 'active')"
            );
            $insert->execute(array(
                'user_id' => $user['id'], 'product_id' => $productId,
                'amount' => $amount, 'term' => $plan['term_months'],
            ));
            $investmentId = (int) $pdo->lastInsertId();
            Ledger::debit($pdo, $accountId, $amount, 'investment', (string) $investmentId, (int) $user['id']);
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

        Audit::record((int) $user['id'], 'investment.created', 'investment', $investmentId);
        Response::json(array('id' => $investmentId, 'status' => 'active'), 201);
    }

    /** Liste les placements appartenant au membre connecté. */
    public function myInvestments(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT i.id, p.name AS product, i.amount, i.start_date, i.maturity_date, i.status
             FROM investments i JOIN investment_products p ON p.id = i.product_id
             WHERE i.user_id = :user_id ORDER BY i.id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('investments' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Dépose une demande de prêt, qui reste en attente de décision financière. */
    public function requestLoan(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $productId = filter_var($request->input('product_id'), FILTER_VALIDATE_INT);
        $amount = $this->amount($request->input('amount'));
        if (!$productId || $amount === null) {
            Response::json(array('error' => 'Produit de prêt et montant valide requis.'), 422);
        }
        $pdo = Database::connection();
        $product = $pdo->prepare(
            "SELECT id, minimum_amount, maximum_amount FROM loan_products
             WHERE id = :id AND status = 'active' LIMIT 1"
        );
        $product->execute(array('id' => $productId));
        $plan = $product->fetch(PDO::FETCH_ASSOC);
        if (!$plan || Money::compare($amount, (string) $plan['minimum_amount']) < 0
            || Money::compare($amount, (string) $plan['maximum_amount']) > 0) {
            Response::json(array('error' => 'Produit indisponible ou montant hors limites.'), 422);
        }

        $insert = $pdo->prepare(
            "INSERT INTO loan_applications (user_id, account_id, product_id, requested_amount, status)
             VALUES (:user_id, :account_id, :product_id, :amount, 'pending')"
        );
        $insert->execute(array(
            'user_id' => $user['id'], 'account_id' => $this->accountId((int) $user['id']),
            'product_id' => $productId, 'amount' => $amount,
        ));
        $id = (int) $pdo->lastInsertId();
        Audit::record((int) $user['id'], 'loan.requested', 'loan_application', $id);
        Response::json(array('id' => $id, 'status' => 'pending'), 201);
    }

    /** Liste les demandes et prêts du membre connecté. */
    public function myLoans(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT l.id, p.name AS product, l.requested_amount, l.approved_amount,
                    l.remaining_balance, l.status,
                    l.review_note, l.created_at
             FROM loan_applications l JOIN loan_products p ON p.id = l.product_id
             WHERE l.user_id = :user_id ORDER BY l.id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('loans' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Effectue un remboursement partiel ou total d'un prêt depuis le compte membre. */
    public function repayLoan(Request $request, array $params): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $amount = Money::normalize($request->input('amount'));
        if ($amount === null) {
            Response::json(array('error' => 'Montant de remboursement positif requis.'), 422);
        }

        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                "SELECT id, account_id, remaining_balance FROM loan_applications
                 WHERE id = :id AND user_id = :user_id AND status = 'approved' FOR UPDATE"
            );
            $statement->execute(array('id' => (int) $params['id'], 'user_id' => $user['id']));
            $loan = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$loan || $loan['remaining_balance'] === null) {
                $pdo->rollBack();
                Response::json(array('error' => 'Prêt approuvé introuvable.'), 404);
            }
            if (Money::compare($amount, (string) $loan['remaining_balance']) > 0) {
                $pdo->rollBack();
                Response::json(array('error' => 'Le remboursement dépasse le solde restant du prêt.'), 422);
            }

            Ledger::debit($pdo, (int) $loan['account_id'], $amount, 'loan_repayment', (string) $loan['id'], (int) $user['id']);
            $entryId = (int) $pdo->lastInsertId();
            $payment = $pdo->prepare(
                'INSERT INTO loan_payments (loan_id, amount, ledger_entry_id) VALUES (:loan_id, :amount, :entry_id)'
            );
            $payment->execute(array('loan_id' => $loan['id'], 'amount' => $amount, 'entry_id' => $entryId));

            $remaining = $this->subtractMoney((string) $loan['remaining_balance'], $amount);
            $status = Money::compare($remaining, '0.00') === 0 ? 'repaid' : 'approved';
            $update = $pdo->prepare(
                'UPDATE loan_applications SET remaining_balance = :remaining, status = :status WHERE id = :id'
            );
            $update->execute(array('remaining' => $remaining, 'status' => $status, 'id' => $loan['id']));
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
        Audit::record((int) $user['id'], 'loan.repayment', 'loan_application', (int) $params['id'], array('amount' => $amount));
        Response::json(array('loan_id' => (int) $params['id'], 'payment' => $amount, 'remaining_balance' => $remaining, 'status' => $status));
    }

    /** Enregistre la métadonnée d'une pièce KYC; le fichier sécurisé est hors racine web. */
    public function submitKycDocument(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $type = trim((string) $request->input('document_type', ''));
        $file = $request->file('document');
        $allowedTypes = array('identity', 'proof_of_address', 'income_proof');
        if (!in_array($type, $allowedTypes, true) || !$file || $file['error'] !== UPLOAD_ERR_OK
            || $file['size'] > 5 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
            Response::json(array('error' => 'Document invalide; PDF, JPEG ou PNG de 5 Mo maximum requis.'), 422);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $extensions = array('application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png');
        if (!isset($extensions[$mime])) {
            Response::json(array('error' => 'Format de document non autorisé.'), 422);
        }

        $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'kyc';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Impossible de préparer le stockage privé des documents.');
        }
        $storedName = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
        $destination = $directory . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new \RuntimeException('Impossible de stocker le document envoyé.');
        }

        $statement = Database::connection()->prepare(
            "INSERT INTO kyc_documents (user_id, document_type, storage_name, mime_type, status)
             VALUES (:user_id, :document_type, :storage_name, :mime_type, 'pending')"
        );
        $statement->execute(array(
            'user_id' => $user['id'], 'document_type' => $type,
            'storage_name' => $storedName, 'mime_type' => $mime,
        ));
        $id = (int) Database::connection()->lastInsertId();
        Audit::record((int) $user['id'], 'kyc.submitted', 'kyc_document', $id);
        Response::json(array('id' => $id, 'status' => 'pending'), 201);
    }

    /** Affiche au membre l'état de vérification de ses propres pièces. */
    public function myKycDocuments(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT id, document_type, status, review_note, created_at, reviewed_at
             FROM kyc_documents WHERE user_id = :user_id ORDER BY id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('documents' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Ouvre un ticket de support lié au membre connecté. */
    public function openTicket(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $subject = trim((string) $request->input('subject', ''));
        $message = trim((string) $request->input('message', ''));
        if ($subject === '' || strlen($subject) > 180 || $message === '' || strlen($message) > 5000) {
            Response::json(array('error' => 'Sujet et message requis (limites de longueur respectées).'), 422);
        }
        $statement = Database::connection()->prepare(
            "INSERT INTO support_tickets (user_id, subject, message, status)
             VALUES (:user_id, :subject, :message, 'open')"
        );
        $statement->execute(array('user_id' => $user['id'], 'subject' => $subject, 'message' => $message));
        $id = (int) Database::connection()->lastInsertId();
        Audit::record((int) $user['id'], 'support.ticket_opened', 'support_ticket', $id);
        Response::json(array('id' => $id, 'status' => 'open'), 201);
    }

    /** Liste uniquement les tickets du membre connecté. */
    public function myTickets(Request $request): void
    {
        $user = Auth::requireRole($request, self::MEMBER_ROLES);
        $statement = Database::connection()->prepare(
            'SELECT id, subject, message, staff_reply, status, created_at, updated_at
             FROM support_tickets WHERE user_id = :user_id ORDER BY id DESC'
        );
        $statement->execute(array('user_id' => $user['id']));
        Response::json(array('tickets' => $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Retourne l'identifiant du compte personnel ou échoue explicitement si absent. */
    private function accountId(int $userId): int
    {
        $statement = Database::connection()->prepare('SELECT id FROM accounts WHERE user_id = :user_id LIMIT 1');
        $statement->execute(array('user_id' => $userId));
        $id = $statement->fetchColumn();
        if (!$id) {
            throw new \RuntimeException('Le compte financier du membre est introuvable.');
        }
        return (int) $id;
    }

    /** Valide un montant décimal sans le convertir en flottant. */
    private function amount($value): ?string
    {
        return Money::normalize($value);
    }

    /** Soustrait deux montants au format fixe; le remboursement est borné au solde. */
    private function subtractMoney(string $balance, string $payment): string
    {
        $balanceParts = explode('.', $balance, 2);
        $paymentParts = explode('.', $payment, 2);
        $balanceCents = (int) $balanceParts[0] * 100 + (int) ($balanceParts[1] ?? '0');
        $paymentCents = (int) $paymentParts[0] * 100 + (int) ($paymentParts[1] ?? '0');
        $remaining = $balanceCents - $paymentCents;
        return intdiv($remaining, 100) . '.' . str_pad((string) ($remaining % 100), 2, '0', STR_PAD_LEFT);
    }
}
