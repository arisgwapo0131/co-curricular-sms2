# 🌐 Universal Deployment Guide: Cloud & Local Environments
## Bestlink College of the Philippines — Co-Curricular Management System

This guide provides end-to-end instructions for deploying and running the BCP Co-Curricular Management System in **Local Development** (XAMPP, PHP Built-in Server, Docker Compose) and **Cloud Environments** (Railway, Render, Fly.io, AWS, TiDB Cloud, and Custom VPS).

---

## 📑 Table of Contents

1. [Local Development: XAMPP (Windows / macOS / Linux)](#1-local-development-xampp)
2. [Local Development: Docker Compose](#2-local-development-docker-compose)
3. [Local Development: PHP Built-in Web Server](#3-local-development-php-built-in-server)
4. [Cloud Deployment: Railway (Recommended 1-Click)](#4-cloud-deployment-railway)
5. [Cloud Deployment: Render (Render Blueprint)](#5-cloud-deployment-render)
6. [Cloud Deployment: Remote Managed MySQL (TiDB / AWS RDS / Aiven)](#6-remote-managed-cloud-mysql)
7. [Cloud Deployment: Fly.io & Generic Containers](#7-flyio--generic-cloud-containers)
8. [Database Diagnostics & Health Checks](#8-database-diagnostics--health-checks)
9. [Default System Accounts](#9-default-system-accounts)

---

## 1. Local Development: XAMPP

Ideal for Windows/macOS/Linux workstations running standard Apache and MySQL/MariaDB.

### Steps:
1. **Clone or Place Repository in htdocs**:
   ```bash
   # Windows default location:
   c:\xampp\htdocs\bcp
   ```
2. **Start Services in XAMPP Control Panel**:
   - Start **Apache** (Port 80 / 443).
   - Start **MySQL** (Port 3306).
3. **Environment Setup**:
   - The repository comes pre-configured for XAMPP default settings (`127.0.0.1:3306`, user `root`, blank password, database `sms_db`).
   - If not already present, copy `.env.example` to `.env`:
     ```bash
     copy .env.example .env
     ```
4. **Automated Database Setup**:
   - Open your terminal or Command Prompt inside the project folder:
     ```bash
     php app/shared/cli_setup.php
     ```
   - Alternatively, visit `http://localhost/bcp/app/shared/setup.php` in your browser.
5. **Access the Application**:
   - Web Portal: `http://localhost/bcp/`
   - Diagnostics: `http://localhost/bcp/db_check.php`

---

## 2. Local Development: Docker Compose

Ideal for containerized development with zero local PHP/MySQL dependencies installed on your host machine.

### Prerequisites:
- [Docker Desktop](https://www.docker.com/products/docker-desktop/) installed and running.

### Steps:
1. **Start the Application Stack**:
   ```bash
   docker compose up -d --build
   ```
2. **Verify Containers**:
   ```bash
   docker compose ps
   ```
   You will see two services:
   - `sms_app`: Apache + PHP 8.2 runtime running on `http://localhost:8080`
   - `sms_db`: MySQL 8.0 running on `localhost:3307`
3. **Database Auto-Provisioning**:
   - On first start, MySQL automatically loads `database/sms_db.sql` and `database/modules/12_rbac_and_master_data.sql`.
   - The `sms_app` container runs `app/shared/cli_setup.php` on startup to seed all accounts and opportunities.
4. **Access the Application**:
   - Web Portal: `http://localhost:8080/`
   - Diagnostics: `http://localhost:8080/db_check.php`
5. **Stopping Containers**:
   ```bash
   docker compose down
   ```

---

## 3. Local Development: PHP Built-in Server

Ideal for quick development or debugging without XAMPP or Docker.

### Steps:
1. Ensure PHP 8.2+ and MySQL are installed and in your `PATH`.
2. Start the built-in server from the project root:
   ```bash
   php -S 0.0.0.0:8000
   ```
3. Open `http://localhost:8000/` in your browser.

---

## 4. Cloud Deployment: Railway

Railway provides seamless Docker container hosting with private networking to managed MySQL.

### Steps:
1. Push your repository to **GitHub**.
2. Go to [Railway](https://railway.app) $\rightarrow$ **+ New Project** $\rightarrow$ **Deploy from GitHub repo**.
3. Select this repository. Railway will detect `railway.json` and `Dockerfile`.
4. **Add MySQL Service**:
   - Inside the same project canvas, click **+ New** $\rightarrow$ **Database** $\rightarrow$ **Add MySQL**.
5. **Link Variables in Web Service**:
   - Click on your **Web Service** card $\rightarrow$ **Variables** $\rightarrow$ **Add Reference**:
     - `MYSQL_URL` $\rightarrow$ Select `${{MySQL.MYSQL_URL}}`
   - *(Optional Recommended Variables)*:
     - `MYSQLHOST` $\rightarrow$ `${{MySQL.MYSQLHOST}}`
     - `MYSQLPORT` $\rightarrow$ `${{MySQL.MYSQLPORT}}`
     - `MYSQLUSER` $\rightarrow$ `${{MySQL.MYSQLUSER}}`
     - `MYSQLPASSWORD` $\rightarrow$ `${{MySQL.MYSQLPASSWORD}}`
     - `MYSQLDATABASE` $\rightarrow$ `${{MySQL.MYSQLDATABASE}}`
     - `APP_ENV` $\rightarrow$ `production`
     - `APP_DEBUG` $\rightarrow$ `false`
6. **Generate Public Domain**:
   - Go to **Settings** $\rightarrow$ **Networking** $\rightarrow$ **Generate Domain** (e.g. `bcp-sms.up.railway.app`).
7. **Automated Startup**:
   - `docker-entrypoint.sh` automatically binds dynamic `$PORT`, responds to health checks at `/healthz.php`, and runs `app/shared/cli_setup.php` asynchronously.

---

## 5. Cloud Deployment: Render

Deploy using Render's 1-Click Infrastructure as Code Blueprint (`render.yaml`).

### Steps:
1. Push your repository to **GitHub**.
2. Go to [Render Dashboard](https://dashboard.render.com/) $\rightarrow$ **Blueprints** $\rightarrow$ **New Blueprint Instance**.
3. Connect your repository. Render will automatically detect `render.yaml`.
4. Render will automatically provision:
   - Web Service (`bcp-co-curricular-sms`) using `Dockerfile`
   - Managed Database (`bcp-sms-db`) running MySQL
5. Click **Apply**. In ~2 minutes, your live cloud application will be online!

---

## 6. Remote Managed Cloud MySQL

If hosting your database on **TiDB Cloud**, **Aiven**, **PlanetScale**, or **AWS RDS**:

1. Add your cloud credentials to your hosting service variables or `.env`:
   ```ini
   DB_HOST=gateway01.ap-southeast-1.prod.aws.tidbcloud.com
   DB_PORT=4000
   DB_DATABASE=bcp_sms
   DB_USERNAME=your_username
   DB_PASSWORD=your_password
   DB_SSL=true
   ```
2. The connection engine in `app/shared/db.php` automatically negotiates SSL (`MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT`) and handles multi-tier retries.

---

## 7. Fly.io & Generic Cloud Containers

To deploy on [Fly.io](https://fly.io):

```bash
# 1. Launch Fly app
fly launch --no-deploy

# 2. Attach existing database or set DATABASE_URL
fly secrets set DATABASE_URL="mysql://user:pass@host:3306/sms_db"

# 3. Deploy
fly deploy
```

The system includes:
- Dynamic `$PORT` handling in `docker-entrypoint.sh`.
- Apache `mpm_prefork` module for robust concurrent execution.
- Auto-restart policies on container failover.

---

## 8. Database Diagnostics & Health Checks

Use these endpoints to verify server and database health at any time:

| Endpoint | Protocol | Description |
|---|---|---|
| `/healthz.php` | HTTP GET | Instant lightweight JSON health check (returns HTTP 200 in <50ms for container orchestrators) |
| `/health.php` | HTTP GET | Secondary health check alias |
| `/db_check.php` | Web / CLI | Full database diagnostics, table counts, user verification, and connection latency |
| `php db_check.php --json` | CLI | Machine-readable JSON output for automated CI/CD pipelines |

---

## 9. Default System Accounts

The system automatically initializes authentic accounts with standard bcrypt hashes:

| Role | Username | Password | Email / Routing |
|---|---|---|---|
| **Super Admin** | `super.admin` | `Bcp@SuperAdmin2026!` | Institutional Core System Authority |
| **System Admin** | `scc.admin` | `Admin@123` | Institutional Administrator |
| **OSA Staff** | `osa.staff` | `Staff@123` | Office of Student Affairs |
| **SSC Officer** | `ssc.officer` | `Ssc@123` | Supreme Student Council |
| **Club Adviser** | `bsit.adviser` | `Adviser@123` | Danilo Santos (ITS #82) |
| **Student** | `bsit.student` | `Bcp@Test2026!` | Primary Student Portal Account |
