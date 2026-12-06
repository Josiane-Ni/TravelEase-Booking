# TravelEase — Integrated Travel Booking & Management Platform

TravelEase is a full-stack travel booking and agency management **simulation** built with **Laravel 13** (REST API, Sanctum stateful SPA authentication, MySQL, DomPDF) and **React 19** (Vite 8, Material UI 7, React Hook Form, Zod, Recharts).

It supports end-to-end flight, hotel, and holiday package discovery, temporary inventory holds, simulated wallet/mock-card checkout, email OTP verification, PDF itinerary generation, policy-based cancellations and refunds, role-based portals for **Customers**, **Travel Agents**, and **Administrators**, plus fraud monitoring and reporting.

---

## Tech Stack

| Layer | Technologies |
|---|---|
| **Backend** | PHP 8.3+, Laravel 13, Laravel Sanctum 4, Barryvdh Laravel DomPDF 3, MySQL |
| **Frontend** | React 19, Vite 8, Material UI (MUI) v7, MUI X DataGrid, React Router 7, React Hook Form, Zod, Axios, Recharts |
| **Testing** | PHPUnit 12 (Laravel Feature/Unit tests), Vitest 4 + Testing Library (Frontend), Python HTTP live workflow test |

---

## Key Features

### Public & Customer Experience
- **Authentication & Security:** Registration (Customer or Travel Agent), 6-digit email OTP verification (`OtpService`), Sanctum cookie/CSRF session auth, password reset, and profile/password management.
- **Discovery & Customization:** Search and filter flights (by airline, class, seat map), hotels (room types, daily availability), and holiday packages (customizable options and pricing).
- **Hold & Checkout Flow:** Server-calculated quotes, 10-minute seat/room holds with automatic expiry (`schedule:work`), promo code validation, and simulated wallet or mock-card checkout.
- **Post-Booking Management:** Confirmed booking details, travel document checklist updates, downloadable **PDF itineraries**, and policy-driven cancellations with automatic wallet refunds and seat/room release.
- **Wallet, Loyalty & Reviews:** Wallet balance top-ups and transaction history, loyalty points tracking, in-app notifications, and verified customer reviews/ratings.

### Travel Agent Portal
- Role-protected agent dashboard with booking and commission insights.
- Corporate client directory management (create and update agent-owned corporate clients).

### Administrator Portal
- User management (roles and active/inactive status).
- Full CRUD management for **Airlines & Flights**, **Hotels & Room Types**, **Holiday Packages**, and **Promotions**.
- **Fraud Monitoring:** Flag review workflow and automated fraud scanning.
- **Audit & Reporting:** Read-only audit logs, overview analytics, filtered CSV exports, and PDF reports.

---

## Repository Structure

```text
TravelEase-Booking/
├── laravel source/          # Laravel 13 backend API & built SPA entry (public/)
├── travelease-frontend/     # React 19 + Vite 8 frontend source
├── docs/                    # Architecture, API contracts, DB design, setup & testing guides
├── scripts/                 # Local dev & verification runners (dev.ps1, dev.sh, verify.sh)
├── tests/                   # End-to-end HTTP workflow tests (tests/http/live_workflow.py)
└── deliverables/            # Project deliverables
```

---

## Prerequisites

- **PHP 8.3+** with `pdo_mysql`, `mbstring`, `openssl`, `gd`/`dom` extensions
- **Composer**
- **Node.js 20+** and **npm**
- **MySQL 8.x** (e.g., XAMPP MySQL on `127.0.0.1:3306` or containerised MySQL)

---

## Getting Started

### 1. Backend Setup (`laravel source/`)

```bash
cd "laravel source"
composer install
cp .env.example .env
php artisan key:generate
```

Configure your database and app URLs in `laravel source/.env`:

```dotenv
APP_URL=http://127.0.0.1:8000
FRONTEND_URL=http://127.0.0.1:5175

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=travelease
DB_USERNAME=your_db_user
DB_PASSWORD=your_db_password
```

Run migrations and seed demo data (requires `APP_ENV=local` and `TRAVELEASE_DEMO_PASSWORD` set in `.env`):

```bash
php artisan migrate --seed
```

### 2. Frontend Setup (`travelease-frontend/`)

```bash
cd travelease-frontend
npm install
```

To build the production frontend bundle and serve it directly from Laravel (`http://127.0.0.1:8000`):

```bash
npm run build
```

Then copy the contents of `travelease-frontend/dist/` into `laravel source/public/`.

### 3. Running Locally

**Windows (PowerShell):**
```powershell
.\scripts\dev.ps1
```

**Linux / macOS:**
```bash
./scripts/dev.sh
```

This starts:
- **Laravel API & SPA server:** `http://127.0.0.1:8000` (health check: `http://127.0.0.1:8000/up`)
- **Laravel Scheduler:** `php artisan schedule:work` (handles booking hold expiration and travel reminders)
- **React Dev Server (HMR):** `http://127.0.0.1:5175`

---

## Email & OTP Configuration

By default, `MAIL_MAILER=log` writes verification OTP emails to `laravel source/storage/logs/laravel.log`.
To deliver OTP emails to a real inbox (such as Gmail), update `laravel source/.env` with your SMTP credentials and an App Password:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=your-email@gmail.com
MAIL_PASSWORD="your-16-char-app-password"
MAIL_FROM_ADDRESS="your-email@gmail.com"
MAIL_FROM_NAME="${APP_NAME}"
```

After editing `.env`, run `php artisan config:clear` and restart `php artisan serve`.

---

## Demo Accounts

When seeded in `local` or `testing` environments (`TravelEaseSeeder`), demo accounts are created for all three roles using the password configured in `TRAVELEASE_DEMO_PASSWORD` in `laravel source/.env`:

- **Admin:** `admin@travelease.test`
- **Travel Agents:** `agent@travelease.test` (`agent2@travelease.test`, `agent3@travelease.test`)
- **Customers:** `customer@travelease.test` (through `customer10@travelease.test`)

> Do not deploy demo accounts or local `.env` secrets to production.

---

## Testing & Verification

**Backend (PHPUnit):**
```bash
cd "laravel source"
php artisan test
```

**Frontend (Vitest):**
```bash
cd travelease-frontend
npm test
```

**Full Verification & Live HTTP Workflow:**
```bash
./scripts/verify.sh
python3 tests/http/live_workflow.py
```

---

## Documentation

Additional technical and user documentation is available in `docs/`:
- [Setup Guide](docs/setup-guide.md)
- [Architecture](docs/architecture.md)
- [Database Design](docs/database-design.md)
- [API Documentation](docs/api-documentation.md)
- [Security](docs/security.md)
- [Testing](docs/testing.md)
- [Frontend Design & Components](docs/frontend-components.md)
- [User Guide](docs/user-guide.md)
