# Backend Ekonopam (PHP + MySQL)

API REST de démonstration destinée à une application d'épargne, d'investissement et de prêt. Le code suit les rôles visibles dans le diagramme : `super_admin`, `finance_admin`, `user_admin`, `verification_admin`, `support_agent` et `member`.

> **Important :** ce projet est un socle pédagogique. Les dépôts, retraits, placements et prêts sont inscrits dans un registre interne de démonstration. Aucun transfert vers une banque, un portefeuille mobile ou un prestataire de paiement n'est effectué. Ne pas utiliser pour gérer de vrais fonds avant audit, conformité locale, tests de sécurité et intégration à un prestataire agréé.

## Contenu

- `public/` : point d'entrée HTTP et règles de réécriture Apache.
- `src/Core/` : connexion PDO, requête JSON, réponse JSON et routeur.
- `src/Security/` : authentification Bearer et contrôle d'accès par rôle.
- `src/Controllers/` : opérations des membres, agents, personnel financier et administrateurs.
- `src/Services/` : registre comptable, validation monétaire et journal d'audit.
- `database/schema.sql` : tables, relations, index et offres de démonstration.
- `storage/kyc/` : pièces KYC privées, stockées hors de la racine publique.

Les commentaires du code sont en français et décrivent le rôle des fonctions.

## Installation locale (WAMP)

1. Démarrer Apache et MySQL depuis WAMP.
2. Créer la base et ses tables dans PowerShell :

   ```powershell
   Get-Content -Raw 'C:\wamp64\www\ekonopam\backend\database\schema.sql' | & 'C:\wamp64\bin\mysql\mysql8.0.31\bin\mysql.exe' -u root -p
   ```

   Si le compte root WAMP n'a pas de mot de passe, retirer `-p`.
3. Copier `.env.example` vers `.env`, puis renseigner l'utilisateur et le mot de passe MySQL. Le fichier `.env` est lu automatiquement par `src/bootstrap.php` et ignoré par Git.
4. Configurer Apache pour que le **DocumentRoot** pointe vers `backend/public` (recommandé). Ne pas rendre `backend/` public : il contient la configuration et le stockage privé.
5. Régler `CORS_ORIGIN` sur l'adresse exacte du frontend; l'origine par défaut est `http://localhost:3000`.
6. S'assurer que PHP possède les extensions `pdo_mysql` et `fileinfo`, et que l'utilisateur Apache peut écrire dans `backend/storage/`.

## Créer le premier administrateur

1. Appeler `POST /api/v1/auth/register` pour créer un compte avec une adresse courriel que vous contrôlez.
2. Avec un accès administrateur à MySQL, attribuer le rôle super administrateur à **ce compte précis** :

   ```sql
   UPDATE users
   SET role = 'super_admin'
   WHERE email = 'admin@example.com';
   ```

3. Se connecter ensuite avec `POST /api/v1/auth/login`. Ne laissez pas l'inscription publique ouverte en production sans contrôle d'identité et de conformité.

Les autres comptes du personnel se créent de la même façon, puis le super administrateur leur affecte leur rôle avec `PATCH /api/v1/admin/users/{id}/role`.

## Démarrer le serveur de développement

Dans PowerShell, depuis le dossier `backend` :

```powershell
& 'C:\wamp64\bin\php\php8.2.0\php.exe' -S 127.0.0.1:8080 -t public public/index.php
```

Le point d'entrée est `http://127.0.0.1:8080/api/v1`. Pour les appels authentifiés, fournir `Authorization: Bearer <access_token>`. Le jeton est aléatoire, il n'est stocké qu'en condensat SHA-256 dans la base et expire après `TOKEN_TTL_HOURS`.

Exemple d'inscription :

```json
{
  "full_name": "Awa Exemple",
  "email": "awa@example.com",
  "password": "un-mot-de-passe-de-10-caracteres"
}
```

## Principales routes

| Méthode | Route | Rôle / usage |
|---|---|---|
| POST | `/auth/register` | Création d'un membre |
| POST | `/auth/login` | Connexion et création de jeton |
| GET / POST | `/me`, `/auth/logout` | Profil courant et fermeture de session |
| GET | `/products/investment`, `/products/loan` | Catalogue actif (membre) |
| GET | `/account`, `/transactions` | Solde et mouvements du membre courant |
| POST / GET | `/deposits`, `/withdrawals` | Soumettre un dépôt ou retrait à vérifier |
| POST / GET | `/investments` | Placer une somme et voir ses placements |
| POST / GET | `/loans` | Demander un prêt et consulter ses demandes |
| POST | `/loans/{id}/repayments` | Rembourser un prêt approuvé |
| POST / GET | `/kyc-documents` | Envoyer une pièce KYC et consulter son état |
| POST / GET | `/support/tickets` | Ouvrir et consulter les demandes de support |
| GET | `/staff/queue?type=deposits\|withdrawals\|loans\|kyc\|tickets` | File selon le rôle |
| POST | `/staff/{deposits\|withdrawals\|loans\|kyc-documents}/{id}/decision` | Décision du personnel habilité |
| GET / POST | `/staff/kyc-documents/{id}/file`, `/staff/tickets/{id}/reply` | Vérification KYC et support |
| GET / PATCH | `/admin/users`, `/admin/users/{id}/status`, `/admin/users/{id}/role` | Comptes et rôles |
| GET / PUT | `/admin/settings`, `/admin/settings/{key}` | Paramètres généraux |
| GET | `/admin/audit-log`, `/admin/reports/financial` | Audit et indicateurs agrégés |

Toutes les routes sauf inscription et connexion exigent un jeton. Les états valides pour les décisions financières sont `approved` et `rejected`; une pièce KYC utilise `verified` ou `rejected`.

Pour `POST /kyc-documents`, envoyer une requête `multipart/form-data` avec le champ `document_type` (`identity`, `proof_of_address` ou `income_proof`) et un fichier dans le champ `document`.

## Notes de conception

- Les mots de passe utilisent `password_hash()` / `password_verify()`.
- Toutes les requêtes SQL contenant des données utilisateur sont préparées avec PDO.
- Les soldes sont stockés en `DECIMAL`, modifiés dans une transaction et verrouillés avec `SELECT ... FOR UPDATE`; les débits refusent un solde insuffisant.
- Chaque décision financière verrouille également sa demande, pour éviter les doubles validations.
- Les pièces acceptées sont PDF/JPEG/PNG (5 Mo maximum), renommées aléatoirement et rangées hors du répertoire public; leur téléchargement exige le rôle de vérification. Le fichier `storage/.htaccess` bloque aussi leur accès direct sous Apache.
- Les jetons, mots de passe et fichiers KYC ne sont pas exposés dans les réponses ordinaires.
- `APP_DEBUG=true` est réservé au développement. Mettre `APP_DEBUG=false` et `APP_ENV=production` en production, imposer HTTPS et définir un compte MySQL dédié avec permissions minimales.
- Le modèle ne remplace pas un échéancier réglementaire, le calcul contractuel d'intérêts, la conformité KYC/AML, les notifications, ni la réconciliation d'un véritable prestataire de paiement.
