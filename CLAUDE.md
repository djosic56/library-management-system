# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.
# Projekt Standardi

## Tech Stack
- Frontend: HTML5/CSS3/JavaScript, Bootstrap 5+
- Backend: PHP 8+, MySQL
- Jezik: Hrvatski

## Coding Standardi
- Implementiraj proper error handling i input validaciju
- PHP best practices za type safety
- Bootstrap 5+ komponente

## Struktura projekta



## Project Overview

**Library Management System** - PHP-based web application for managing books, authors, and publishing workflow.

- **Type:** Publishing/Editorial workflow management
- **Stack:** PHP 8+ with PDO, MySQL, Bootstrap 5, jQuery
- **Database:** `jsistem_ap` (local) / `danko1_apcl` (production server)

## Server & Deployment

### Production Server
- **SSH Alias:** `archaeonews`
- **Connection:** `ssh archaeonews`
- **Path:** `~/web/j-sistem.hr/public_html/ap/`
- **Full path:** `/home/danko1/web/j-sistem.hr/public_html/ap/`
- **Backup location:** `~/tmp/`
- **Database:** `danko1_apcl`
- **URL:** https://j-sistem.hr/ap/

### Local Development
- **Path:** `D:\home\sites\j-sistem\web\ap\`
- **Deployment staging:** `D:\home\sites\j-sistem\web\ap_deploy\`

### Quick Deployment Commands
```bash
# Upload single file
scp file.php archaeonews:~/web/j-sistem.hr/public_html/ap/

# Upload multiple files
scp file1.php file2.php archaeonews:~/web/j-sistem.hr/public_html/ap/

# Check PHP syntax on server
ssh archaeonews "cd ~/web/j-sistem.hr/public_html/ap && php -l file.php"

# Create backup before deployment
ssh archaeonews "cd ~/web/j-sistem.hr/public_html/ap && tar -czf ~/tmp/backup_\$(date +%Y%m%d_%H%M%S).tar.gz ."
```

**IMPORTANT:** Never upload `config.php` - it contains production credentials and is already configured on server.

## Database Configuration

Database connection is configured in `config.php`:
- Local: `jsistem_ap` database
- Production: `jsistem_apcl` database
- Connection: PDO with UTF-8 charset
- User constants: `USER_LEVEL_ADMIN = 1`, `USER_LEVEL_USER = 2`

### Key Database Tables

- `users` - User accounts (admin/regular users)
- `book` - Books with status, pages, dates, formatting, invoice flag
- `author` - Author information (fname, name, email)
- `book_author` - Many-to-many relationship between books and authors
- `status` - Book workflow statuses (editing, correction, finished, etc.)
- `formating` - Book format types
- `history` - Book status change history
- `user_log` - Action logging
- `login_attempt` - Login attempt tracking for rate limiting

**IMPORTANT:** The `login_attempt` table was missing on production server initially. If deploying to new environment, ensure this table exists (see structure in `functions.php` comments or use provided SQL).

## Architecture & File Structure

### Core Files

- **config.php** - Database connection, session configuration, constants (not in git; copy from `config.example.php`)
- **functions.php** - Shared utility functions (auth, CSRF, validation, data retrieval)
- **header.php** - Navigation bar (shows Admin menu only for level 1 users)
- **footer.php** - Page footer
- **login.php** - User authentication with rate limiting and CSRF protection

### Main Application Pages

- **index.php** - Dashboard with book status overview, counts, and quick actions
- **books.php** - Book management (CRUD operations, search, filtering, pagination)
- **authors.php** - Author management (CRUD operations, search, pagination)
- **statistics.php** - Statistics by status, year, and format (admin only)
- **manage_users.php** - User management (admin only)
- **users.php** - User activity logs (admin only)
- **backup.php** - Database backup functionality (admin only)
- **change_password.php** - Password change for logged-in users

### Data Export Files

- **export_books_csv.php** - CSV export for books
- **get_book_history.php** - Retrieve book status history

### Author proofs (tracking of PDF versions sent to authors)

- **proof_api.php** + **js/proof_tracking.js** - "Author proofs" popup in books.php; records by hand, never sends mail
- **src/Services/ProofRules.php** - reminder deadlines (no database); **ProofTrackingService.php** - rounds and events
- Tables `book_round`, `book_send`, `book_event`: apply `migrations/2026_12_28_create_proof_tracking.sql` before deploying the code

## Key Functions (functions.php)

### Authentication & Authorization

- `require_login()` - Redirect to login if not authenticated
- `is_admin()` - Check if user has admin privileges (level === 1)
- `require_admin()` - Require admin access or redirect
- `check_login_attempts($username, $ip)` - Rate limiting check
- `log_login_attempt($username, $user_id, $ip, $success)` - Log login attempts

**CRITICAL:** `is_admin()` uses strict comparison `(int)$_SESSION['level'] === USER_LEVEL_ADMIN` to prevent type coercion issues.

### Security Functions

- `generate_csrf_token()` - Generate CSRF token for forms
- `validate_csrf_token($token)` - Validate CSRF token
- `csrf_field()` - Output hidden CSRF input field
- `verify_csrf()` - Verify CSRF on POST requests (dies on failure)

### Data Functions

- `get_statuses()` - Get all book statuses
- `get_formatings()` - Get all formatting types

### Validation & Sanitization

- `validate_email($email)` - Email format validation
- `sanitize_string($input)` - HTML escape and trim input

## Application Workflow

### Book Status Management

Books progress through different statuses tracked in the `status` table. The dashboard (index.php) shows:
- Books by status (1-4) with counts and total pages
- Status 4 books filtered by date (configurable: `$status_filter_date`)
- Status 4 books without invoice (special tracking)
- Email integration to send book lists for corrections/invoicing

### User Roles

**Admin (level = 1):**
- Full CRUD operations on books and authors
- User management
- Statistics and reports
- Database backups
- Sees Admin menu in navigation

**Regular User (level = 2):**
- Read-only access to Books and Authors (search, filter, history, CSV export)
- No add, edit or delete on books and authors (server returns 403)
- Full access to Tools (Graphycs, Transfer, PDF, Check)
- Can change own password
- No access to the Admin section (Admin menu hidden, pages redirect)

**Anonymous:** no access; every page and API requires login.

### Book Data

Books can have:
- **Pages:** 0 or positive integer (0 is allowed, negative is not)
- **Dates:** Start date and finish date (finish must be >= start)
- **Status:** Workflow status (editing, correction, finished, etc.)
- **Formatting:** Format type (e.g., epub, pdf, etc.)
- **Invoice:** Boolean flag (0 or 1)
- **Note:** Optional text field
- **Multiple authors:** Many-to-many relationship via `book_author` table

## Security Features

### Session Management

- Sessions configured with HTTPOnly, Strict SameSite cookies
- Session regeneration on login (using `session_regenerate_id(false)` to preserve data)
- Session ends after 30 minutes of inactivity or when the user is deleted; a changed user level applies at once (`AuthHelper::validateSession()`)

### CSRF Protection

- All POST forms include CSRF token via `csrf_field()`
- `verify_csrf()` called at start of POST handlers
- Failure results in HTTP 403 and script termination

### Rate Limiting

- Login attempts tracked in `login_attempt` table
- Max 5 failed attempts per username or IP within 15 minutes
- Lockout message displayed when limit exceeded

### Input Validation

- All user input sanitized and validated
- Prepared statements used for all database queries (prevents SQL injection)
- Email validation using `filter_var()`
- Numeric validation for pages, IDs, etc.

## Common Development Tasks

### Adding a New Book

1. Use "Add Book" modal in books.php
2. Required: Title
3. Optional: Pages (0 or positive integer), dates, status, format, invoice flag, note
4. Authors can be added via autocomplete (searches after 3 characters)
5. Form includes CSRF protection

### Modifying Book Status

Status changes are tracked in the `history` table. When changing status:
1. Update `book.id_status`
2. Insert record into `history` table with timestamp
3. Dashboard automatically reflects changes

### Searching & Filtering

Books page supports:
- Search by title
- Search by author name
- Filter by status
- Filter by invoice flag (0/1)
- Sort by: id, title, date_start, date_finish (ASC/DESC)
- Pagination (20 items per page, configurable via `ITEMS_PER_PAGE`)

### Database Backup

Admin users can create SQL backups via backup.php:
- Generates complete SQL dump with structure and data
- Includes all tables
- Downloads as .sql file with timestamp

## Important Notes

### Local vs Production

When deploying to production server:
1. Update database name in `config.php` if different
2. Ensure `login_attempt` table exists
3. Check file permissions for upload/export functionality
4. Verify session directory is writable

### Error Handling

- Database errors logged via `error_log()`
- User-friendly messages shown to end users
- Detailed errors only in server logs (not exposed to users)

### Email Integration

Dashboard includes mailto: links to send book lists via email:
- Status 3 (corrections) - sends list of books needing correction
- Status 4 without invoice - sends list for invoicing
- URL encoding uses `str_replace('+', '%20', urlencode())` for proper spacing

### Performance Considerations

- Pagination used on all list views to limit query results
- GROUP_CONCAT used for author names in book queries
- Indexes on common search fields (username, ip_address, attempted_at)

## Known Issues & Solutions

### Issue: Admin menu visible to non-admin users
**Solution:** Ensure `is_admin()` uses strict comparison: `(int)$_SESSION['level'] === USER_LEVEL_ADMIN`

### Issue: HTTP 500 on login
**Solution:** Check if `login_attempt` table exists. Create it if missing.

### Issue: Pages field doesn't allow 0
**Solution:** Input fields should have `min="0"` and validation should check `$pages !== '' && $pages !== null && $pages < 0`

### Issue: Session lost after login
**Solution:** Use `session_regenerate_id(false)` instead of `true` to preserve session data

## Claude Code Dopuštenja

Sljedeće operacije su odobrene i mogu se izvršavati bez dodatnog pitanja:

### Deployment
- Upload datoteka na produkcijski server putem `scp` na `archaeonews`
- SSH naredbe za provjeru PHP sintakse na serveru
- Provjera statusa servera
- MySQL upiti na serveru za dijagnostiku i debug

### Git operacije
- `git add` - staging datoteka
- `git commit` - commitanje promjena
- `git push` - push na remote (origin/main)
- `git status`, `git diff`, `git log` - pregled stanja
- Brisanje `.git/index.lock` ako blokira operacije

### Lokalne operacije
- Čitanje i uređivanje svih PHP, JS, CSS datoteka u projektu
- Kreiranje privremenih datoteka za commit poruke
- Brisanje privremenih datoteka

### Lokalni resursi
- Čitanje slika s lokalnog diska (npr. `D:\JSISTEM\`)

### Sistemske informacije
- `wmic` naredbe za pregled hardvera (CPU, RAM, diskovi, GPU, matična ploča)
- `systeminfo` za sistemske informacije
- `tasklist`, `taskkill` za upravljanje procesima

### Web pretraživanje
- Pretraživanje cijena i dostupnosti hardvera na hrvatskim trgovinama (HGspot, Instar, Links, Protis, Nabava.net)
- Dohvaćanje cijena s web stranica (WebFetch)
- Pretraživanje specifikacija hardvera
- Usporedba proizvoda i preporuke konfiguracija

### Napomena
- **NIKAD** ne uploadati `config.php` na server
- Za git lock probleme: `cmd //c "del /f /q .git\index.lock 2>nul & git ..."`

## Korisnik

- **Ime:** Danko
- **Uloga:** Developer/Administrator projekta
- **Lokacija slike:** `D:\JSISTEM\danko.jpg`
- **Fun fact:** Ljubitelj čili paprika 🌶️

## Razvojno računalo

- **CPU:** Intel Core i5-10600K @ 4.10GHz
- **RAM:** 16 GB (2x 8GB)
- **GPU:** NVIDIA Quadro P1000
- **Sistemski disk:** Samsung SSD 980 PRO 1TB
- **Storage:**
  - WDC WD40EFRX 4TB (interni)
  - WDC WD2005FBYZ 2TB (interni)
  - WD My Book 4TB (eksterni)
  - WD My Passport 5TB (eksterni)
  - WD Elements 5TB (eksterni)
