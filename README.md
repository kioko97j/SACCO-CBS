# SACCO Core Banking System

A core banking system for Kenyan deposit-taking (FOSA/BOSA) SACCOs, built to the *SACCO Core Banking System Functional Specification*.

| Layer | Technology |
|---|---|
| Backend API | Laravel 13 (PHP 8.3+), Sanctum token auth |
| Database | MySQL / MariaDB (XAMPP) |
| Frontend | React 19 + Vite, Tailwind CSS v4, TanStack Query, React Router, Recharts |
| Integrations | M-Pesa Daraja (C2B, STK Push, B2C, balance, status, reversal), bank statement import / EFT batch, SMS gateway, USSD (Africa's Talking format) |

All 19 modules from the specification are implemented. Each module has two parts:

- **Setup**: products, parameters, GL mapping, workflows and rules. The System Administrator maintains these.
- **Operations**: the day-to-day transactions.

The System Administrator assigns every right through **roles and a permission matrix** (`module.screen.action`, for example `loans.disbursement.create`). Each user's menu shows only the screens their roles allow, and the API enforces the same rights on every request.

---

## 1. Prerequisites

- **XAMPP** with PHP 8.3 or newer and MySQL/MariaDB. Start **MySQL** from the XAMPP Control Panel.
- **Composer** (`tools/composer.phar` is included).
- **Node.js 20+** and npm.
- These PHP extensions must be enabled in `C:\xampp\php\php.ini` (remove the leading `;`): `zip`, `intl`, `gd`, `sodium`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`.
  - Alternatively, use the wrapper `tools/php.sh` from Git Bash. It loads `zip`, `intl`, `gd` and `sodium` on the command line.

## 2. Install

```bash
# 1) Create the database (phpMyAdmin or the MySQL console)
#    CREATE DATABASE sacco_cbs CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

# 2) Backend
cd backend
cp .env.example .env            # DB_* defaults match XAMPP: root with no password, database sacco_cbs
php ../tools/composer.phar install
php artisan key:generate
php artisan migrate --seed      # chart of accounts, roles, products, settings and demo data
php artisan storage:link

# 3) Frontend
cd ../frontend
npm install
```

To start with an empty institution (no demo members, loans or receipts), set `SEED_DEMO_DATA=false` in `backend/.env` before seeding. To rebuild the database from scratch at any time, run `php artisan migrate:fresh --seed`. **This deletes all data.**

## 3. Run (development)

Use two terminals:

```bash
cd backend  && php artisan serve          # API on http://127.0.0.1:8000
cd frontend && npm run dev                # UI  on http://localhost:5173 (proxies /api to Laravel)
```

| URL | Who |
|---|---|
| http://localhost:5173/login | Staff |
| http://localhost:5173/portal | Members (self-service portal) |

`php artisan serve` handles one request at a time. That is fine for one tester. For several users, serve `backend/public` through XAMPP Apache (see §8).

## 4. Default users (demo seed)

Every user's password is **`Password@123`**. Change these passwords before going live.

| Username | Role | Typical use |
|---|---|---|
| `admin`, `admin2` | System Administrator | Setup, users, roles. Two administrators exist so maker-checker on admin changes can be demonstrated. |
| `ceo` | CEO / Manager | Approves journals, member registration, exits and B2C |
| `finance` | Finance / Accountant | GL, vouchers, period close, reports |
| `credit` / `creditmgr` | Credit Officer / Credit Manager | Loan applications and appraisal / first-level approval |
| `committee`, `board` | Credit Committee / Board | Higher loan approval bands |
| `teller` / `supervisor` | Teller / Senior Teller | Counter, tills, vault, approval of large withdrawals |
| `service` | Customer Service | Member registration and profile changes |
| `recovery` | Recovery Officer | Arrears worklist |
| `auditor` | Internal Auditor | Read-only access and the audit trail |
| `hr` | HR Manager | Employees, salary cards, payroll and payslips |
| `registry` | Registry | Zones and stations, delegates, member file dispatch and recall |

Demo members `M000001` to `M000008` have deposits, shares, savings and loans. For the member portal, choose **Activate**, enter the member number, and request a code. In simulation mode the code is shown on screen. Then set a 4-digit PIN. Very simple PINs such as `1234` are rejected.

## 5. How the system is organised

- **Workspace layout.** The window has a ribbon (a *File* menu, and a *Home* tab with shortcuts such as Treasury, File Tracking and Approvals), a navigation pane on the left, and module buttons at the bottom of the pane. Each module button opens an area: Administration, Front Office, Loan Origination, Accounts, Registry, Dashboard, Human Resources, Micro-Credit and Control. The pane shows that area as a *Navigate → Setup / Operations* tree. Every screen opens in its own tab. The ribbon and pane can be collapsed, and *Lock* (in the title bar or *File* menu) hides the screen until the password is entered again.
- **Modules.** Besides membership, deposits, shares, savings, loans, collections, check-off, the GL, the bank, M-Pesa, teller, assets and reports, the system covers:
  - **Human Resources & Payroll:** departments, designations, salary heads and job groups, employees with scanned PDF documents, salary cards, and salary processing. Processing computes PAYE bands, NSSF, SHIF and the Housing Levy. Closing the period needs a second officer's approval, posts the payroll journal (net pay to FOSA accounts or salaries payable, SACCO deductions to members' accounts) and locks the period for good. Payslips are printable.
  - **Registry:** zones and stations, station linkage, delegates and directors, and member file tracking (dispatch, receive, recall, and a catalogue with movement history).
  - **Micro-Credit:** credit officers and solidarity groups with officials. One group receipt is apportioned to members' deposits, shares, savings or default allocation in a single posting.
  - **Treasury & Cheques:** bank ↔ treasury ↔ teller cash movements under dual control, with a printed slip (denominations, amount in words, signature lines); cash withdrawal requests; external cheques (deposit with a hold, banking, clearance or unpay with charges); in-house cheques (write, print with amount in words and padded figures, mark paid, cancel and reverse); and cheque books.
  - **Stores:** suppliers, inventory categories, units and package types, the item catalogue with re-order levels, and stock receipts and issues at weighted average cost.
- **Light and dark mode.** The sun/moon button in the title bar (also in the *File* menu, on the login page and in the member portal) switches the theme. The choice is remembered on that computer; with no choice made, the computer's own light/dark setting is used. Printouts are always black on white.
- **Dashboard analytics.** The dashboard has four tabs. *Overview*: balances, prudential ratios against their limits, and trends. *Loans & risk*: collection efficiency, interest yield, disbursements against collections, arrears ageing and the loan pipeline. *Savings & members*: savings inflows against outflows, channel mix, members by age and gender, and branch performance. *Financial performance*: income against expenses and the monthly surplus or deficit. Every chart has a *Table* button that shows its figures.
- **Printouts.** The treasury slip, payslip, in-house cheque, teller receipt and loan appraisal summary print on their own, without the rest of the window.
- **Setup and Operations per module.** Each module has *Operations* and *Setup* screens. Most setup tables (branches, products, charges, workflows, employers, shortcodes and others) use one schema-driven setup engine (`backend/config/setup_resources.php`). Key/value parameters (institution, security, GL mapping, M-Pesa rules and others) are settings screens.
- **Rights.** Go to *System Administration → Setup → Roles & Permissions* and tick view / create / edit / delete / approve / reverse / export / run per screen. Segregation-of-duties rules stop conflicting rights from being given to the same user.
- **Maker-checker.** Financial and sensitive actions create an approval request: manual journals, reversals, loan approval (by amount band and insider status), member registration and exit, profile changes, suspense allocation, B2C, write-offs, till differences, user and role changes, and others. The maker can never approve their own request. Approvers work from **Approvals** in the sidebar. To send every setup change to a second administrator as well, turn on *Security & Password Policy → Setup changes need a second administrator*.
- **Accounting.** Every transaction posts a balanced journal through the GL mapping (*General Ledger → Setup → System GL Mapping*). Member sub-ledgers reconcile to their control accounts. Use the *Control Reconciliation* report to check this.
- **Business date and End of Day.** Transactions use the system business date shown in the header. *System Administration → End of Day* runs interest accrual, arrears ageing and classification, penalties, standing orders, FD maturities and dormancy, and then rolls the date forward. EOD is blocked while any till is open.
- **Licence category.** Set `institution.licence_category` to `DT` (FOSA enabled) or `NWDT`. When it is `NWDT`, the FOSA modules (savings, teller, FD) are hidden.
- **Audit.** Every create, change, approval, login and posting is written to an immutable audit trail with the user, time, IP address, and before/after values.

## 6. M-Pesa, SMS, USSD and bank

- **Simulation mode is on by default** (*M-Pesa → Setup → M-Pesa Rules & Limits*). STK, B2C and balance calls complete locally. *M-Pesa Receipts → Simulate C2B payment* injects a paybill payment. The account reference is the member's FOSA savings account number (for example `01ORD00000033`); new applicants pay the registration fee with their ID number, until the fee is paid; payments with any other reference go to suspense for staff to allocate.
- **Going live:**
  1. Enter the Daraja consumer key/secret, passkey, initiator and security credential under *M-Pesa → Setup → Shortcodes & Credentials*. Secrets are encrypted and never shown again after saving.
  2. Set `mpesa.callback_base_url` to your public HTTPS domain.
  3. Click **Register URLs**.
  4. Turn simulation off.
- **Callback endpoints** (public, restricted by Safaricom IP whitelist):
  - `POST /api/mpesa/c2b/validation`
  - `/c2b/confirmation`
  - `/stk/callback`
  - `/b2c/result`
  - `/b2c/timeout`
  - `/balance/result`
- **USSD:** `POST /api/ussd` (Africa's Talking format: `sessionId`, `phoneNumber`, `text`).
- **SMS:** the default driver is `log`, so messages are recorded in *Notifications → Message Log* and not sent. Configure the gateway credential under *System Administration → Integration Credentials*.
- **Bank:** import CSV statements, reconcile them, and export EFT batches under *Bank Integration*.

## 7. Project layout

```
backend/
  config/cbs.php               modules, screens, actions, default roles
  config/setup_resources.php   schema for every generic Setup table and settings screen
  app/Services/                business logic (Posting, Loan, Mpesa, Teller, Eod, Report ...)
  app/Http/Controllers/Api/    REST controllers, one per module
  routes/api.php               all endpoints, with permission middleware per route
  database/seeders/            chart of accounts, roles and rights, reference data, demo data
frontend/
  src/App.jsx                  routing, plus the screen registry keyed by module.screen
  src/pages/setup/             generic Setup screen (schema-driven) and settings screen
  src/pages/<module>/          operations screens
  src/pages/portal/            member self-service portal
tools/php.sh, tools/composer.phar
```

## 8. Free online demo (Render)

The root `Dockerfile` builds one image holding the React app, the API and a MariaDB database with sample data. To host it, sign in to Render with GitHub and open <https://render.com/deploy?repo=https://github.com/kioko97j/SACCO-CBS>.

- The free plan sleeps after 15 minutes without visitors; the next visit takes about a minute.
- Every restart or new deployment returns the database to the sample data. **Never enter real members' records.**
- SMS and M-Pesa are simulated.

## 9. Production checklist

1. In `backend/.env`, set `APP_ENV=production`, `APP_DEBUG=false` and `SEED_DEMO_DATA=false`, and use a dedicated MySQL user with a strong password.
2. Run `npm run build` in `frontend/`. Serve `frontend/dist` and `backend/public` from Apache over HTTPS. Send `/api/*` to Laravel, and send every other path to `frontend/dist/index.html` (SPA fallback).
3. Change every seeded password and review roles and limits. Disable M-Pesa simulation only after the live credentials are tested.
4. Back up the `sacco_cbs` database daily.
5. Check the payroll rates under *Human Resources → Setup → Statutory Rates* (PAYE bands, personal relief, NSSF tiers, SHIF, Housing Levy) against the current KRA, NSSF and SHA rates before the first payroll run. The seeded values are only a starting point.
