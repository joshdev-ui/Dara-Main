# DARA (dara-app) — plain PHP + PostgreSQL

Centralized web system for Dahab's Upholstery Shop and Aria Aeshia Rental Services.
This is the working back-end build on schema **v9** (v8 + additive v9 changes). See `CONTRACT_SHEET.md`
for every page and form, and the "still to build" list.

## Requirements

- PHP 8.2+ with `pdo_pgsql` (we run 8.5 at `C:\php85`)
- PostgreSQL 13+ (we run 18)

## First-time setup

1. Create the database and role (as postgres superuser, one time):
   ```
   psql -U postgres -f ZCodeProject/dara_create_db.sql
   ```
2. Load the schema + seed data (as the `dara` user):
   ```
   psql -h localhost -U dara -d dara -f db/schema_v8.sql
   psql -h localhost -U dara -d dara -f db/schema_v9.sql
   psql -h localhost -U dara -d dara -f db/schema_v10.sql
   psql -h localhost -U dara -d dara -f db/seed.sql
   psql -h localhost -U dara -d dara -f db/seed.sql
   ```
3. Copy `config.example.php` to `config.php` if it doesn't exist yet, and
   check the DB credentials match yours.

## Run it (local dev)

```
cd C:\Users\acer\ZCodeProject\dara-app
C:\php85\php.exe -S localhost:8000
```

Open http://localhost:8000 — log in with any test account:

| Email | Role | Password |
|---|---|---|
| admin@dara.test | Admin | password |
| sales@dara.test | Sales Staff | password |
| inventory@dara.test | Inventory Staff | password |
| delivery@dara.test | Delivery Staff | password |
| worker@dara.test | Upholstery Worker | password |
| juan@dara.test | Customer | password |
| maria@dara.test | Customer | password |

(With XAMPP instead: copy this folder to `htdocs/dara-app` and set
`BASE_URL` to `'/dara-app'` in `config.php`.)

## The happy path to demo

1. **juan@dara.test** → Catalog → Monoblock Chair → pick dates → Reserve.
2. **sales@dara.test** → Dashboard → review the pending reservation → Approve
   (delivery or pickup). Order + transaction created; stock deducted.
3. Still as sales → order page → Record payment (cash) → receipt number issued.
4. Still as sales → Schedule delivery (pick Dom Driver).
5. **delivery@dara.test** → open the trip → Start delivery → Delivered.
   If the customer still has to pay, choose "I received the cash" and the payment is saved.
6. **juan@dara.test** → My Appointments → Book (e.g. "re-upholster 4 chairs") →
   **sales** → Appointments → Approve → Complete with an assessment note.
7. **inventory@dara.test** → Materials → mark fabric "used in service" (can be
   linked to that appointment).
8. **admin@dara.test** → Dashboard → see the queued SMS notifications pile up.

## Sending SMS notifications

The four customer notifications are queued in the `notifications` table as things
happen (reservation received/approved, delivery, full payment). Deliver them:

```
php tools/send_notifications.php --dry    # preview what would be sent (default without API key)
php tools/send_notifications.php          # send for real via Semaphore
```

To go live: create a free account at semaphore.co, request sender name **DARA**
(approval takes up to 5 business days), then paste your API key into
`config.php` (`SEMAPHORE_API_KEY`). Cost: ₱0.56 per message. Messages are
auto-cleaned to plain text so the peso-sign/Unicode billing trap can't hit us.

## The AI module (demand forecasting)

`ai/forecast.py` (Python + XGBoost) reads the `monthly_item_demand` view,
learns each item's seasonality and trend, and predicts the current month's
demand per item into the `demand_forecasts` table. The admin dashboard shows
the forecast with restock advice and a "Re-run forecast now" button.

```
python ai/forecast.py                 # run by hand
php tools/generate_history.php        # (re)generate the 2-year sales history the AI trains on
```

Packages: `pip install xgboost pandas scikit-learn psycopg2-binary`
(versions in VERSIONS.md). Credentials are read from config.php.

## Shop motion and hero video

- `assets/motion/storefront.css` centers the shop pages and sets the plain bold font
  (visitors and customers only; staff pages are unchanged).
- `assets/motion/storefront.js` runs Lenis smooth scroll, the GSAP scroll animations,
  the hero video and the live catalog filters.
- `assets/motion/chair.js` draws the 3D armchair on the Upholstery page (Three.js).
- GSAP, Lenis, Three.js and the font are stored in `assets/motion`, so they work offline.
- **Hero video:** save any clip as `assets/motion/hero.mp4` and the home page uses it.
  Without that file it streams "Carpenter marking a piece of wood" from Mixkit
  (Mixkit Stock Video Free License), which needs internet.

## 3D product viewer

A product can have an optional 3D model. Set `items.model_path` to a `.glb`
file under `assets/models/` (the column comes from `db/schema_v10.sql`). The
product page then shows a Photo / View in 3D switch; items without a model are
unchanged.

- `assets/model-viewer-tabs.js` handles the switch (plain script, ~2 KB).
- `assets/model-viewer.js` is the viewer, using Three.js from jsDelivr. It is
  fetched, along with the model, only when the customer opens the 3D tab.
- `assets/model-viewer.css` styles the switch and viewer.
- The product page carries an import map; Three.js's loader imports the core by
  the bare name `three`, which browsers cannot resolve without it.

If the library or model cannot be loaded, the page falls back to the photo.
Keep models small (a few MB at most). To prepare one, see the scripts in
`../model-work/` (`shrink_textures.py`, `validate_glb.py`).

## Where things live

```
config.php          DB credentials (gitignored — keep it that way)
docs/               project docs (ROADMAP.md, CONTRACT_SHEET.md, VERSIONS.md, SECURITY_CHANGES.md, etc.)
tools/              CLI scripts (send_notifications.php, generate_history.php, expire_pending.php)
assets/             CSS (dara.css, style.css), JS, images, and 3D models
lib/db.php          PDO connection
lib/auth.php        session auth + role guards (require_role)
lib/helpers.php     CSRF, flash messages, money/date formatting
lib/mailer.php      Brevo email sender (credentials email; safe without key)
lib/notify.php      queue_notification() — writes the notifications table
partials/           head (nav) + foot — replace these to reskin everything
customer/ sales/ inventory/ delivery/ worker/ admin/   one folder per role
db/                 schema_v8.sql + schema_v9.sql + schema_v10.sql + seed.sql + seed_images.sql
```

## Security features already in (panel-defense talking points)

Mapped to the OWASP Top 10 (2021), the list of the ten most common web security risks.

| OWASP category | What DARA does about it | Where |
|---|---|---|
| A01 Broken Access Control | Every protected page calls `require_role()` before any work. Customers only reach their own orders, reservations, appointments and payments. A deactivated account is rejected on every request. | `lib/auth.php`, `customer/*.php` |
| A02 Cryptographic Failures | Passwords are hashed with bcrypt, never stored plain. The session cookie is HttpOnly, SameSite=Lax and Secure on HTTPS. API keys live in `config.php` (gitignored) or in hosting environment variables. The live database link requires SSL. | `lib/auth.php`, `config.example.php`, `DEPLOYMENT.md` |
| A03 Injection | Every query is a PDO prepared statement. Output goes through `e()`. Photo uploads accept JPG, PNG and WebP only (real file type checked) under random names. Report exports neutralise spreadsheet formulas. | `lib/db.php`, `lib/helpers.php`, `inventory/item_edit.php`, `admin/reports.php` |
| A04 Insecure Design | Money (`amount_paid + balance_due = total_due + damage_penalty`) and stock (never negative) are enforced by the database. Overpaying is blocked. The last active admin cannot deactivate themselves. | `db/schema_v8.sql`, `sales/*.php`, `profile.php` |
| A05 Security Misconfiguration | Errors are hidden on the hosted site (`DARA_DEBUG`) and written to the log instead. Internal folders are blocked from the web. `X-Content-Type-Options`, `X-Frame-Options` and `Referrer-Policy` are set. Command-line scripts refuse web requests. | `config.example.php`, `.htaccess`, `tools/*.php` |
| A06 Vulnerable and Outdated Components | Versions are pinned and recorded: PHP 8.5.7, PostgreSQL 18.4, Three.js 0.170.0 (no known vulnerability). | `VERSIONS.md` |
| A07 Identification and Authentication Failures | Login lockout (5 failures, then a 2-minute cooldown) and a generic error message. Session ID renewed at login. Signed out after 30 minutes idle. Demo passwords are replaced on the public site. | `login.php`, `lib/auth.php`, `db/rotate_seed_passwords.php` |
| A08 Software and Data Integrity Failures | The PayMongo webhook accepts a call only when its HMAC-SHA256 signature and timestamp check out, then re-confirms the payment with PayMongo. | `webhook_paymongo.php`, `lib/paymongo.php` |
| A09 Security Logging and Monitoring Failures | Logins, lockouts, password and account changes, reservation decisions, webhook results and dashboard-assistant questions each write one line to the server log, never a password. | `lib/helpers.php` (`security_log`) |
| A10 Server-Side Request Forgery | The server only calls fixed hosts (PayMongo, Brevo, Semaphore, Gemini). No address typed by a user is ever requested. | `lib/paymongo.php`, `lib/mailer.php`, `lib/notify.php`, `lib/gemini.php` |

Also in place: a CSRF token on every form, checked with `hash_equals()`; no page caching after login; every stock movement logged append-only.

**Not built on purpose (more than a capstone needs):** strict Content-Security-Policy, two-factor login, CAPTCHA, HSTS.
