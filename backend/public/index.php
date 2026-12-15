<?php
/*
 * FICHIER : public/index.php
 * ROLE : point d'entree HTTP unique de l'API REST Ekonopam.
 * FONCTION : charge bootstrap.php, active les en-tetes CORS autorises,
 *            instancie les controleurs, declare toutes les routes publiques,
 *            membres, personnel et administration, puis distribue la requete.
 * DEPENDANCES : src/bootstrap.php, Router, Request, les quatre controleurs
 *               metier et le gestionnaire central de reponses.
 * SECURITE : les exceptions sont journalisees sans exposer leur detail en production;
 *            APP_DEBUG=true permet seulement de voir le message en developpement.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\MemberController;
use App\Controllers\StaffController;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

$router = new Router();
$auth = new AuthController();
$member = new MemberController();
$staff = new StaffController();
$admin = new AdminController();

// Autorise explicitement l'origine du frontend configurée dans l'environnement.
$allowedOrigin = getenv('CORS_ORIGIN') ?: 'http://localhost:3000';
if (isset($_SERVER['HTTP_ORIGIN']) && hash_equals($allowedOrigin, $_SERVER['HTTP_ORIGIN'])) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
}

// Routes publiques : création d'un compte membre et ouverture de session.
$router->post('/api/v1/auth/register', array($auth, 'register'));
$router->post('/api/v1/auth/login', array($auth, 'login'));

// Routes disponibles à tout utilisateur connecté.
$router->get('/api/v1/me', array($auth, 'me'));
$router->post('/api/v1/auth/logout', array($auth, 'logout'));

// Routes de l'espace membre.
$router->get('/api/v1/products/investment', array($member, 'investmentProducts'));
$router->get('/api/v1/products/loan', array($member, 'loanProducts'));
$router->get('/api/v1/account', array($member, 'account'));
$router->get('/api/v1/transactions', array($member, 'transactions'));
$router->post('/api/v1/deposits', array($member, 'requestDeposit'));
$router->get('/api/v1/deposits', array($member, 'myDeposits'));
$router->post('/api/v1/withdrawals', array($member, 'requestWithdrawal'));
$router->get('/api/v1/withdrawals', array($member, 'myWithdrawals'));
$router->post('/api/v1/investments', array($member, 'invest'));
$router->get('/api/v1/investments', array($member, 'myInvestments'));
$router->post('/api/v1/loans', array($member, 'requestLoan'));
$router->get('/api/v1/loans', array($member, 'myLoans'));
$router->post('/api/v1/loans/{id}/repayments', array($member, 'repayLoan'));
$router->post('/api/v1/kyc-documents', array($member, 'submitKycDocument'));
$router->get('/api/v1/kyc-documents', array($member, 'myKycDocuments'));
$router->post('/api/v1/support/tickets', array($member, 'openTicket'));
$router->get('/api/v1/support/tickets', array($member, 'myTickets'));

// File d'attente et décisions réservées aux équipes habilitées.
$router->get('/api/v1/staff/queue', array($staff, 'queue'));
$router->post('/api/v1/staff/deposits/{id}/decision', array($staff, 'decideDeposit'));
$router->post('/api/v1/staff/withdrawals/{id}/decision', array($staff, 'decideWithdrawal'));
$router->post('/api/v1/staff/loans/{id}/decision', array($staff, 'decideLoan'));
$router->post('/api/v1/staff/kyc-documents/{id}/decision', array($staff, 'decideKyc'));
$router->get('/api/v1/staff/kyc-documents/{id}/file', array($staff, 'downloadKycDocument'));
$router->post('/api/v1/staff/tickets/{id}/reply', array($staff, 'replyToTicket'));

// Administration des comptes employés, paramètres et historique d'audit.
$router->get('/api/v1/admin/users', array($admin, 'users'));
$router->patch('/api/v1/admin/users/{id}/status', array($admin, 'changeUserStatus'));
$router->patch('/api/v1/admin/users/{id}/role', array($admin, 'changeUserRole'));
$router->get('/api/v1/admin/settings', array($admin, 'settings'));
$router->put('/api/v1/admin/settings/{key}', array($admin, 'updateSetting'));
$router->get('/api/v1/admin/audit-log', array($admin, 'auditLog'));
$router->get('/api/v1/admin/reports/financial', array($admin, 'financialReport'));

try {
    $router->dispatch(Request::fromGlobals());
} catch (Throwable $exception) {
    error_log((string) $exception);
    $message = getenv('APP_DEBUG') === 'true'
        ? $exception->getMessage()
        : 'Une erreur interne est survenue.';
    Response::json(array('error' => $message), 500);
}
