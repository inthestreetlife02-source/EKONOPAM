-- ============================================================================
-- FICHIER : database/schema.sql
-- ROLE : definit integralement la structure initiale de la base de donnees MySQL
--        Ekonopam et les donnees de demonstration necessaires au demarrage.
-- CONTENU : creation de la base utf8mb4, tables des utilisateurs et comptes,
--           sessions, journal comptable, produits, demandes, KYC, tickets,
--           parametres et historique d'audit.
-- UTILISATION : executer ce script une fois avec le client MySQL avant de lancer
--               l'API. Les CREATE TABLE IF NOT EXISTS permettent une reexecution
--               sans recréer les tables deja presentes.
-- RELATIONS : les clés étrangères et les index assurent l'intégrité et accélèrent
--             les lectures; les contraintes CHECK contrôlent notamment les montants.
-- ============================================================================
-- Schéma initial de la base Ekonopam. À exécuter une fois dans MySQL 8.
-- CREATE DATABASE prépare une base qui accepte les caractères français et internationaux.
-- Conventions du schéma : les colonnes id sont des identifiants uniques automatiques;
-- NOT NULL rend une valeur obligatoire, NULL l'autorise absente et DEFAULT fournit une valeur initiale.
-- Les montants utilisent DECIMAL pour éviter les erreurs d'arrondi des nombres flottants.
-- Les clés étrangères protègent les relations entre tables; les index accélèrent les recherches fréquentes.
CREATE DATABASE IF NOT EXISTS ekonopam
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;
-- Toutes les créations de tables et les données de démonstration suivantes ciblent cette base.
USE ekonopam;

-- USERS : identité, rôle et état d'accès de chaque personne inscrite.
-- id est la clé primaire; full_name et email sont les coordonnées de connexion/profil.
-- password_hash contient uniquement le résultat de password_hash(), jamais le mot de passe brut.
-- role détermine les autorisations : super_admin (tous droits), finance_admin (opérations financières),
-- user_admin (gestion des membres), verification_admin (KYC), support_agent (support) et member (client).
-- status vaut active ou suspended et permet de suspendre l'accès sans supprimer le compte.
-- created_at et updated_at suivent les dates de création et de dernière modification.
-- idx_users_role_status accélère les recherches par rôle et état.
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(160) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM(
        'super_admin',
        'finance_admin',
        'user_admin',
        'verification_admin',
        'support_agent',
        'member'
    ) NOT NULL DEFAULT 'member',
    status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_users_role_status (role, status)
) ENGINE=InnoDB;

-- ACCOUNTS : compte financier interne, créé pour chaque membre; les employés n'en ont pas besoin.
-- user_id relie ce compte à son propriétaire; UNIQUE garantit un seul compte par utilisateur.
-- account_number est le numéro public du compte; currency indique la devise (HTG par défaut).
-- balance est le solde décimal; status vaut active, frozen (bloqué) ou closed (fermé).
-- La clé étrangère empêche un compte sans utilisateur, et CHECK interdit un solde négatif.
CREATE TABLE IF NOT EXISTS accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
    account_number VARCHAR(32) NOT NULL UNIQUE,
    currency CHAR(3) NOT NULL DEFAULT 'HTG',
    balance DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    status ENUM('active', 'frozen', 'closed') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_accounts_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT chk_accounts_balance CHECK (balance >= 0)
) ENGINE=InnoDB;

-- SESSIONS : sessions de connexion révocables.
-- user_id désigne le propriétaire; token_hash contient le SHA-256 du jeton, pas le jeton brut.
-- expires_at fixe l'expiration; created_at indique quand la session a été ouverte.
-- token_hash est UNIQUE pour retrouver une session à partir du jeton présenté par le client.
-- ON DELETE CASCADE retire les sessions si le compte utilisateur est supprimé.
-- idx_sessions_expiry aide à retrouver les sessions expirées.
CREATE TABLE IF NOT EXISTS sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_sessions_expiry (expires_at)
) ENGINE=InnoDB;

-- LEDGER_ENTRIES : journal des crédits et débits qui ont effectivement modifié un compte.
-- L'application l'utilise comme un journal append-only : chaque opération crée une nouvelle ligne.
-- account_id identifie le compte; direction indique credit/debit; amount est toujours positif.
-- transaction_type décrit l'opération; reference_type/reference_id relient l'entrée à sa demande.
-- actor_id identifie l'auteur quand il existe; created_at date l'écriture comptable.
-- direction vaut credit (entrée de fonds) ou debit (sortie de fonds); CHECK exige amount > 0.
-- Les index accélèrent l'historique par compte et la recherche d'une opération d'origine.
CREATE TABLE IF NOT EXISTS ledger_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id BIGINT UNSIGNED NOT NULL,
    direction ENUM('credit', 'debit') NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    transaction_type VARCHAR(40) NOT NULL,
    reference_type VARCHAR(40) NOT NULL,
    reference_id VARCHAR(64) NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ledger_account FOREIGN KEY (account_id) REFERENCES accounts(id),
    CONSTRAINT fk_ledger_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_ledger_amount CHECK (amount > 0),
    INDEX idx_ledger_account_date (account_id, id),
    INDEX idx_ledger_reference (reference_type, reference_id)
) ENGINE=InnoDB;

-- INVESTMENT_PRODUCTS : catalogue des offres de placement proposées aux membres.
-- name/description présentent l'offre; annual_rate indique le taux annuel de démonstration.
-- minimum_amount et term_months fixent respectivement le dépôt minimal et la durée du placement.
-- risk_level vaut low, medium ou high; status vaut active ou inactive pour publier/retirer l'offre.
-- CHECK empêche une offre dont le montant minimal est nul ou négatif.
CREATE TABLE IF NOT EXISTS investment_products (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    annual_rate DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
    minimum_amount DECIMAL(18,2) NOT NULL,
    term_months SMALLINT UNSIGNED NOT NULL,
    risk_level ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'low',
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_invest_min CHECK (minimum_amount > 0)
) ENGINE=InnoDB;

-- LOAN_PRODUCTS : catalogue des offres de prêt accessibles aux membres.
-- name/description présentent l'offre; annual_rate indique le taux annuel de démonstration.
-- minimum_amount/maximum_amount encadrent le montant demandé; term_months indique la durée.
-- status permet de publier ou retirer l'offre; CHECK vérifie la cohérence des limites.
CREATE TABLE IF NOT EXISTS loan_products (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    annual_rate DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
    minimum_amount DECIMAL(18,2) NOT NULL,
    maximum_amount DECIMAL(18,2) NOT NULL,
    term_months SMALLINT UNSIGNED NOT NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_loan_limits CHECK (minimum_amount > 0 AND maximum_amount >= minimum_amount)
) ENGINE=InnoDB;

-- INVESTMENTS : placements souscrits par les membres.
-- user_id est le propriétaire; product_id désigne l'offre choisie; amount est le capital placé.
-- start_date et maturity_date enregistrent le début et l'échéance; status suit le placement.
-- Les clés étrangères évitent un placement sans membre ou sans offre.
-- idx_investments_user accélère l'affichage des placements d'un membre.
CREATE TABLE IF NOT EXISTS investments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    start_date DATE NOT NULL,
    maturity_date DATE NOT NULL,
    status ENUM('active', 'matured', 'cancelled') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_investments_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_investments_product FOREIGN KEY (product_id) REFERENCES investment_products(id),
    CONSTRAINT chk_investment_amount CHECK (amount > 0),
    INDEX idx_investments_user (user_id, id)
) ENGINE=InnoDB;

-- LOAN_APPLICATIONS : demandes de prêt et prêts approuvés.
-- user_id est le demandeur; account_id désigne son compte; product_id désigne l'offre choisie.
-- requested_amount est le montant demandé; approved_amount et remaining_balance sont renseignés
-- par le personnel financier lors de l'approbation et du suivi des remboursements.
-- status suit le cycle pending (à examiner), approved (accordé), rejected (refusé), puis repaid (soldé).
-- review_note, reviewed_by et reviewed_at gardent la décision et son auteur.
-- Les index servent aux files de demandes par état et aux listes du membre.
CREATE TABLE IF NOT EXISTS loan_applications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    requested_amount DECIMAL(18,2) NOT NULL,
    approved_amount DECIMAL(18,2) NULL,
    remaining_balance DECIMAL(18,2) NULL,
    status ENUM('pending', 'approved', 'rejected', 'repaid') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(1000) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_loans_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_loans_account FOREIGN KEY (account_id) REFERENCES accounts(id),
    CONSTRAINT fk_loans_product FOREIGN KEY (product_id) REFERENCES loan_products(id),
    CONSTRAINT fk_loans_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_loan_request CHECK (requested_amount > 0),
    INDEX idx_loans_status (status, id),
    INDEX idx_loans_user (user_id, id)
) ENGINE=InnoDB;

-- LOAN_PAYMENTS : détail des remboursements rattachés à une demande de prêt.
-- loan_id indique le prêt; amount indique le paiement; ledger_entry_id relie le débit correspondant.
-- created_at date le paiement; les clés étrangères garantissent les liens vers le prêt et le journal.
-- idx_loan_payments_loan accélère l'historique des paiements d'un prêt.
CREATE TABLE IF NOT EXISTS loan_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    ledger_entry_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_loan_payments_loan FOREIGN KEY (loan_id) REFERENCES loan_applications(id),
    CONSTRAINT fk_loan_payments_ledger FOREIGN KEY (ledger_entry_id) REFERENCES ledger_entries(id),
    CONSTRAINT chk_loan_payment CHECK (amount > 0),
    INDEX idx_loan_payments_loan (loan_id, id)
) ENGINE=InnoDB;

-- DEPOSITS : demandes d'ajout de fonds saisies par un membre et examinées par le personnel.
-- user_id/account_id identifient le propriétaire et le compte à créditer après approbation.
-- amount est le montant demandé; payment_reference conserve la référence fournie par le membre.
-- status vaut pending, approved ou rejected; review_note/reviewed_by/reviewed_at gardent la décision,
-- son commentaire, son auteur et sa date.
-- created_at date la demande; idx_deposits_status alimente la file des demandes à traiter.
CREATE TABLE IF NOT EXISTS deposits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    payment_reference VARCHAR(120) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(1000) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_deposits_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_deposits_account FOREIGN KEY (account_id) REFERENCES accounts(id),
    CONSTRAINT fk_deposits_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_deposit_amount CHECK (amount > 0),
    INDEX idx_deposits_status (status, id)
) ENGINE=InnoDB;

-- WITHDRAWALS : demandes de retrait qui attendent une décision du personnel financier.
-- user_id/account_id identifient le demandeur et le compte à débiter après approbation.
-- amount est le montant demandé; destination précise la destination déclarée du retrait.
-- status vaut pending, approved ou rejected; review_note/reviewed_by/reviewed_at enregistrent
-- le commentaire, l'auteur et la date de la décision.
-- created_at date la demande; idx_withdrawals_status alimente la file de traitement.
CREATE TABLE IF NOT EXISTS withdrawals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    destination VARCHAR(190) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(1000) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_withdrawals_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_withdrawals_account FOREIGN KEY (account_id) REFERENCES accounts(id),
    CONSTRAINT fk_withdrawals_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_withdrawal_amount CHECK (amount > 0),
    INDEX idx_withdrawals_status (status, id)
) ENGINE=InnoDB;

-- KYC_DOCUMENTS : métadonnées des pièces justificatives envoyées pour vérification d'identité.
-- user_id identifie le membre; document_type vaut identity, proof_of_address ou income_proof.
-- storage_name est le nom aléatoire du fichier privé; mime_type indique son format réel.
-- status vaut pending, verified ou rejected; review_note/reviewed_by/reviewed_at suivent la décision.
-- Le contenu du fichier reste dans le stockage privé, pas dans cette table.
-- Les index servent à la file de vérification et à la liste personnelle du membre.
CREATE TABLE IF NOT EXISTS kyc_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    document_type ENUM('identity', 'proof_of_address', 'income_proof') NOT NULL,
    storage_name VARCHAR(80) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    status ENUM('pending', 'verified', 'rejected') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(1000) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_kyc_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_kyc_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_kyc_status (status, id),
    INDEX idx_kyc_user (user_id, id)
) ENGINE=InnoDB;

-- SUPPORT_TICKETS : demandes d'assistance ouvertes par les membres.
-- user_id désigne le demandeur; subject et message contiennent sa demande.
-- staff_reply contient la réponse; status vaut open, in_progress ou resolved;
-- assigned_to désigne l'agent affecté.
-- created_at/updated_at permettent de suivre l'ouverture et la dernière modification.
-- Les index accélèrent les files de tickets par état et les demandes d'un membre.
CREATE TABLE IF NOT EXISTS support_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subject VARCHAR(180) NOT NULL,
    message TEXT NOT NULL,
    staff_reply TEXT NULL,
    status ENUM('open', 'in_progress', 'resolved') NOT NULL DEFAULT 'open',
    assigned_to BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_tickets_staff FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_tickets_status (status, id),
    INDEX idx_tickets_user (user_id, id)
) ENGINE=InnoDB;

-- APP_SETTINGS : paramètres simples de l'application enregistrés sous forme clé/valeur.
-- setting_key identifie le paramètre; setting_value en conserve la valeur textuelle.
-- updated_by indique l'administrateur qui a fait la dernière modification, si disponible.
-- updated_at est automatiquement actualisé lors d'une modification.
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value VARCHAR(500) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- AUDIT_LOGS : historique des actions importantes effectuées dans l'application.
-- actor_id identifie l'auteur; action indique l'événement; entity_type/entity_id désignent la cible.
-- details conserve des données complémentaires au format JSON; ip_address conserve l'adresse source.
-- created_at date l'événement; les index accélèrent les recherches par date et par élément ciblé.
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    details JSON NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_audit_created (created_at),
    INDEX idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB;

-- DONNÉES DE DÉMONSTRATION : insère une offre de placement si elle n'existe pas déjà.
-- La sélection conditionnelle rend la réexécution du schéma idempotente pour cette offre.
INSERT INTO investment_products
    (name, description, annual_rate, minimum_amount, term_months, risk_level, status)
SELECT 'Épargne régulière', 'Placement de démonstration à échéance fixe.', 4.5000, 1000.00, 12, 'low', 'active'
WHERE NOT EXISTS (SELECT 1 FROM investment_products WHERE name = 'Épargne régulière');

-- Insère de la même façon une offre de prêt de démonstration, sans doublon par nom.
INSERT INTO loan_products
    (name, description, annual_rate, minimum_amount, maximum_amount, term_months, status)
SELECT 'Prêt personnel', 'Offre de démonstration soumise à étude de dossier.', 8.5000, 5000.00, 2000000.00, 12, 'active'
WHERE NOT EXISTS (SELECT 1 FROM loan_products WHERE name = 'Prêt personnel');
