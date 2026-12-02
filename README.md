# Installment365 ERP

**Enterprise Multi-Branch Installment Sales, Hire-Purchase Financing & Vehicle Distribution ERP**

[![Backend](https://img.shields.io/badge/Backend-Laravel%2012%20%7C%20PHP%208.2%2B-FF2D20?style=flat-square&logo=laravel&logoColor=white)](./backend)
[![Frontend](https://img.shields.io/badge/Frontend-React%2019%20%7C%20TypeScript%206%20%7C%20Vite%208-61DAFB?style=flat-square&logo=react&logoColor=111827)](./frontend)
[![Styling](https://img.shields.io/badge/UI-Tailwind%20CSS%204%20%7C%20Lucide-38BDF8?style=flat-square&logo=tailwindcss&logoColor=white)](./frontend)
[![Database](https://img.shields.io/badge/Database-MariaDB%20%2F%20MySQL%20InnoDB-003545?style=flat-square&logo=mariadb&logoColor=white)](./backend/database/migrations)
[![Auth](https://img.shields.io/badge/Security-Sanctum%20%7C%20Spatie%20RBAC%20%7C%20TOTP%202FA-16A34A?style=flat-square)](./backend/app/Support/BranchAccess.php)

Installment365 ERP is a production-oriented, single-tenant Enterprise Resource Planning platform tailored for retail electronics, furniture, home appliance, and mobile vehicle distribution businesses. Built with strict branch data isolation, maker-checker financial controls, append-only double-entry ledgers, and atomic stock valuation.

<img width="958" height="497" alt="Screenshot 2026-12-02 162545" src="https://github.com/user-attachments/assets/6f735a0b-3f78-474e-b827-032c3810b32e" />

---

## Table of Contents

- [Core Architecture & Design Principles](#core-architecture--design-principles)
- [Technology Stack](#technology-stack)
- [Repository Structure](#repository-structure)
- [Functional Modules](#functional-modules)
- [Security, Branch Isolation & RBAC](#security-branch-isolation--rbac)
- [Local Setup & Database Seeding](#local-setup--database-seeding)
- [Building & Deploying the Frontend Bundle](#building--deploying-the-frontend-bundle)
- [Testing & Verification](#testing--verification)
- [Artisan Operations & CLI Commands](#artisan-operations--cli-commands)
- [Additional Documentation](#additional-documentation)

---

## Core Architecture & Design Principles

- **Dedicated Client Isolation:** Each company deployment runs on its own isolated database and `system_settings` profile (no shared multi-tenant data mixing).
- **Strict Multi-Branch Access Control:** Branch scoping enforced server-side via `BranchAccess` (`Super Administrator` company-wide, operational roles restricted to assigned `branch_ids`) paired with branch-aware UI selectors and route/action guards.
- **Atomic Financial & Inventory Integrity:** Stock movements, GRN receipts, POS invoices, installment originations, and ledger entries execute inside InnoDB database transactions using `DECIMAL` precision (`ext-bcmath`) and append-only triggers/compensation flows.
- **Maker-Checker Governance:** Dual-authorization workflows for expenses, installment waivers/adjustments, staff wallet/salary advance requests, supplier payments, stock adjustments, and vehicle dispatch approvals.
- **High-Speed SPA Serving:** Code-split React 19 frontend powered by TanStack Query caching and compiled directly into `backend/public/` for unified API + web serving.

---

## Technology Stack

### Backend (`/backend`)
- **Framework & Runtime:** Laravel `^12.0`, PHP `^8.2` (`ext-bcmath`)
- **Authentication & Security:** Laravel Sanctum `^4.3`, `robthree/twofactorauth` `^1.9` (TOTP 2FA), `spatie/laravel-permission` `^6.25`
- **Documents & Infrastructure:** `barryvdh/laravel-dompdf` `^3.1` (PDF certificates/reports), `predis/predis` `^3.7`
- **Testing:** PHPUnit `^11.5` (`phpunit/phpunit`)

### Frontend (`/frontend`)
- **Core:** React `^19.3`, TypeScript `~6.0`, Vite `^8.3`
- **State, Routing & Forms:** React Router `^7.18`, TanStack Query `^5.104`, TanStack Table `^9.3`, React Hook Form `^7.90` + Zod `^4.6`, Axios `^1.20`
- **Styling, Charts & Maps:** Tailwind CSS `^4.3`, Lucide Icons `^1.60`, Recharts `^3.10`, Framer Motion `^14.4`, Leaflet `^1.9`, SheetJS (`xlsx` `^0.18.5`)
- **Testing & Linting:** Vitest `^5.1`, Testing Library (`@testing-library/react`, `@testing-library/jest-dom`), Playwright `^1.65`, Oxlint `^1.88`

---

## Repository Structure

```text
Installment Sales System/
├── backend/                     # Laravel 12 REST API (/api/v1/*) & built SPA host (public/)
│   ├── app/Console/Commands/    # CLI utilities (init, backups, reminders, GL export, stock reorder)
│   ├── app/Http/Controllers/    # Modular API controllers (POS, Installments, Ledger, Finance, Reports, Admin)
│   ├── app/Support/             # BranchAccess scoping, Decimal helpers, Resource definitions
│   ├── database/migrations/     # Schema, reporting views, performance indexes & DB triggers
│   ├── database/seeders/        # PermissionSeeder, TgBrothersSetupSeeder, SupplierSeeder, etc.
│   └── tests/                   # PHPUnit Feature & Unit test suites
├── frontend/                    # React + TypeScript + Vite SPA
│   ├── src/components/          # Reusable UI, Print/PDF layouts (TgA5Invoice, A4CorporateDocument), POS views
│   ├── src/context/             # AuthContext (session, branch selection, permissions) & AppContext
│   ├── src/lib/                 # API client, React Query cache keys, ledger/report helpers
│   ├── src/pages/               # Feature modules (POS, Inventory, Vehicles, Customers, After-Sales, Finance, Settings)
│   └── src/test/                # Vitest component, clean-data & isolation regression suites
├── docs/                        # Environment, connection audits & print stationery audits
├── build.bat                    # Windows build + sync to backend/public + build.zip generator
├── build.sh                     # Linux/macOS build + sync + build.zip generator
└── README_DEPLOYMENT.md         # Server deployment guide using backend.zip artifacts
```

---

## Functional Modules

| Domain | Capabilities |
|---|---|
| **POS, Sales & Quotations** | Fast cash/card/bank/installment POS checkout, held carts persisted in DB, barcode & multi-batch selection, wholesale/retail pricing, quotations & pre-order conversion, A5/Thermal receipt printing |
| **Installments & Collections** | Versioned financing schemes (`zero`, `flat`, `reducing_equal_principal`), automated amortization schedules, overdue penalty & rebate rules, due/arrears aging, collection receipting & maker-checker waivers |
| **Inventory & Procurement** | Multi-branch warehouses & stock locations, FIFO/batch/serial tracking, stock transfers, maker-checker stock adjustments, supplier directory, purchase orders, partial/full GRN receiving & statements |
| **Vehicle & Route Operations** | Delivery fleet registry, loading manifests & ready approvals, route planning with Leaflet GPS tracking, van inventory & mobile van POS, unloading reconciliation & transit damage/discrepancy tracking |
| **Customers & Guarantors** | Branch-scoped customer CRM, NIC privacy gating, KYC document uploads, guarantor directory & branch validation, credit eligibility checks, account statements |
| **After-Sales Service** | Product warranty registration, warranty claim workflow, service job cards & technician assignment, sales returns & refund approvals |
| **Finance, Staff & Ledgers** | Cash shifts & till register close reconciliation, bank accounts & statement reconciliation, cash transfers, expenses & GL categories, staff wallets, salary advances & deductions, fixed assets, 8 accounting ledger views + CSV/A4 printouts |
| **Management & System** | Branch network management, RBAC role permission matrix & user branch allocation, promotions engine, Text.lk SMS gateway & templates, 14+ live analytical reports, audit logs, 2FA/TOTP security, automated DB backup/verify/restore |

---

## Security, Branch Isolation & RBAC

1. **Permission-Gated Endpoints & UI:** Every API route is authorized via Laravel Gates (`PermissionSeeder` defines granular permissions across all modules) and every UI action, tab, modal control, and export button checks `hasPermission(...)`.
2. **Branch Allocation Enforcement:**
   - `Super Administrator` and `Company Administrator` operate across branches (with `Super Administrator` holding unrestricted role/user governance).
   - Regional and operational staff (`Branch Manager`, `Sales Manager`, `Cashier`, `Sales Representative`, `Accountant`, `Auditor`, `Warehouse Manager`, `Collection Officer`, `Vehicle Supervisor`, `Driver`, `HR Officer`) are strictly scoped to their allocated `branch_ids` via `BranchAccess`.
3. **Sensitive Data & Export Controls:**
   - NIC exposure (`?with_nic=1`) requires identity/underwriting permissions.
   - Unit cost and gross margin columns are gated on `products.view_cost` / `inventory.view_cost`.
   - Report and ledger CSV/Excel exports require `reports.export`.
   - Two-factor authentication (`TOTP`) and password complexity enforcement (`PasswordComplexity`) protect administrative logins.

---

## Local Setup & Database Seeding

### 1. Prerequisites
- **PHP** `>= 8.2` (`bcmath`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `gd`, `tokenizer`, `xml`)
- **Composer** `2.x`
- **Node.js** `20+` & **npm** / **pnpm**
- **MariaDB** `10.5+` or **MySQL** `8.0+`

### 2. Backend Setup
```powershell
cd backend
composer install
copy .env.example .env
php artisan key:generate
```

Configure database credentials in `backend\.env` (`DB_CONNECTION=mariadb`, `DB_DATABASE=installment365`, etc.), then initialize the schema:

```powershell
php artisan erp:initialize
php artisan migrate
```

### 3. Seeding Database Data
- **Roles & Permissions only (clean production start):**
  ```powershell
  php artisan db:seed --class=PermissionSeeder
  ```
- **T.G. Electronics / T.G. Brothers Network Setup (Company Profile, Head Office + 5 Branches, Warehouses, Schemes, Roles, Staff Users & Suppliers):**
  ```powershell
  php artisan db:seed --class=TgBrothersSetupSeeder
  ```
- **Full Demo Dataset (optional for staging/QA):**
  ```powershell
  php artisan db:seed
  ```

### 4. Frontend Development Server
```powershell
cd frontend
npm install
npm run dev
```
Start the Laravel API server in a separate terminal:
```powershell
cd backend
php artisan serve
```

---

## Building & Deploying the Frontend Bundle

### PowerShell Quick Build & Sync (`frontend/dist` → `backend/public/`)
Run from the project root (`d:\xampp\htdocs\Installment Sales System`):

```powershell
cd frontend; npm run build; cd ..; Copy-Item -Path "frontend\dist\*" -Destination "backend\public\" -Recurse -Force
```

### Full Automated Packaging (`frontend/dist/` + `backend/public/` + `build.zip`)
- **Windows:**
  ```cmd
  .\build.bat
  ```
- **Linux / macOS:**
  ```bash
  chmod +x build.sh && ./build.sh
  ```

For full server installation using `backend.zip`, refer to [README_DEPLOYMENT.md](./README_DEPLOYMENT.md).

---

## Testing & Verification

### Backend (PHPUnit)
```powershell
cd backend
php artisan test --compact
```

### Frontend (Vitest & TypeScript)
```powershell
npm --prefix frontend test -- --run --maxWorkers=2 --testTimeout=15000
npm --prefix frontend run build
```

### Frontend Lint & End-to-End (Playwright)
```powershell
npm --prefix frontend run lint
npm --prefix frontend run test:e2e
```

---

## Artisan Operations & CLI Commands

| Command | Purpose |
|---|---|
| `php artisan erp:initialize` | Bootstraps baseline ERP directories and configuration checks |
| `php artisan erp:create-admin {email}` | Creates an administrator account interactively (`CreateAdministrator`) |
| `php artisan backup:create` | Creates a timestamped database backup (`CreateDatabaseBackup`) |
| `php artisan backup:verify` | Verifies backup integrity (`VerifyDatabaseBackup`) |
| `php artisan backup:restore` | Restores database from a verified backup (`RestoreDatabaseBackup`) |
| `php artisan collections:notify-due` | Dispatches scheduled SMS reminders for due/overdue installments |
| `php artisan inventory:auto-reorder` | Generates reorder orders for low-stock inventory (`GenerateStockReorderOrders`) |
| `php artisan installments:reconcile-ledger` | Reconciles installment account balances against ledger entries |
| `php artisan accounting:export-gl` | Exports general ledger entries (`ExportGeneralLedger`) |

---

## Additional Documentation

- [Production Deployment Guide](./README_DEPLOYMENT.md)
- [Environment Configuration Reference](./docs/ENVIRONMENT.md)
- [Print Document & Stationery Audit](./docs/PRINT_DOCUMENT_AUDIT.md)
- [Fresh Page Connection Inventory](./docs/FRESH_PAGE_CONNECTION_INVENTORY.md)
