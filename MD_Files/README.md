# CTU E-Clinic - Professional Healthcare Portal

A professional, feature-rich clinic management system built for Cebu Technological University.

## 🚀 Quick Start

### Run locally with XAMPP (real accounts)

1. Make sure the project folder is in XAMPP's `htdocs` directory (for this setup: `C:\xampp\htdocs\CTU-DB E-Clinic`).
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open phpMyAdmin at `http://localhost/phpmyadmin`, select **Import**, and import `api/create_tables.sql`. This creates the `eclinic` database and its tables.
4. For an existing database, back it up and import `api/migrate_nurse_and_services.sql` once after the query-messages migration.
5. Open the login page through Apache, for example `http://localhost/CTU-DB%20E-Clinic/login.html` (use the folder name you copied into `htdocs`).
5. Sign in with an account stored in the MySQL `users` table.

The SQL setup seeds a database-backed admin account: username `admin`, password `admin1232026`. Students can use **Sign Up** with a student ID already registered in the database's `students` table; their password is stored as a hash. The login API creates a PHP session that the clinic assistant uses to verify the signed-in user.

The AI assistant also requires a provider API key configured on the PHP server. Do not put provider keys in frontend code.

### Prerequisites
- PHP 7.4 or higher
- MySQL 5.7 or higher
- XAMPP with Apache and MySQL
- Modern web browser

### Installation Steps

Follow the XAMPP steps above. `api/config.php` connects to host `localhost`, port `3306`, database `eclinic`, user `root`, and an empty password. If your MySQL settings differ, update those values in `api/config.php`.

### Chat setup

The student and clinic staff chat uses the existing query as a conversation and checks for new messages every four seconds while the chat panel is open. It uses the existing PHP/MySQL hosting and does not require WebSockets or a separate server.

- New installations get the `query_messages` table from `api/create_tables.sql`.
- For an existing `eclinic` database, import `api/migrate_query_messages.sql` once through phpMyAdmin. Existing query messages and responses are shown in the chat when the conversation is opened.
- On free hosting, confirm PHP/MySQL are available and that the host allows the required requests. Polling pauses while the dashboard tab is hidden or the chat is closed.

### Password recovery setup

Password recovery is handled in person by clinic staff; it does not use email. Staff verify the student's identity, find the student in **Password Resets** on the admin dashboard, and generate a temporary password. It expires after 24 hours and the student must choose a new password at the next login. Students can also change their password while signed in from **Account Settings → Password & Security**.

- New installations get the password-reset fields and audit table from `api/create_tables.sql`.
- For an existing `eclinic` database, import `api/migrate_password_reset.sql` once through phpMyAdmin. It adds the required user columns and reset audit table. Back up the database first and do not run the one-time migration a second time.
- Give temporary passwords to students privately. The admin screen only displays each generated password once.

### Nurse role and clinic service requests

New databases include the `nurse` role, clinic service catalog, and service-linked appointment requests. For an existing database, back it up, ensure `api/migrate_query_messages.sql` has been run, then import `api/migrate_nurse_and_services.sql` once. The migration keeps existing appointment and chat records; existing appointments remain unassigned to a service.

Administrators can create nurse accounts from **Nurse Accounts**. Nurses can manage published services, appointment requests, and clinic queries, and can view an individual student's profile from an appointment request. The full student roster, student-account changes, and password resets remain Admin-only. Students choose a published service or ask clinic staff for guidance; a nurse or administrator assigns the service, date, and time. The optional daily capacity is enforced when staff schedule an appointment.

### Student signup and profile fields

Signup collects the student's name and academic details from predefined program, year, section, and shift options. Students can later edit those details, along with their contact information, in **My Information**.

- New installations get the student name, year-level, and shift fields from `api/create_tables.sql`.
- For an existing `eclinic` database, back it up and import `api/migrate_student_signup_fields.sql` once through phpMyAdmin. If the `students` table does not have a `section` column, also import `api/migrate_student_section.sql`; this repair migration is safe to re-import. Existing student accounts do not need to be recreated.

### Appointment reminders

The hourly reminder job emails students with an approved appointment that is still in the future. A reminder is sent when the appointment is today, or when it is tomorrow and the local time is at or after `REMINDER_SEND_HOUR`. Each appointment schedule (appointment ID, date, and time) is deduplicated; rescheduling creates a new reminder schedule. Appointments two or more days away are not eligible. Missing or invalid student email addresses are marked as skipped without retrying. Failed sends are retried up to the configured attempt limit.

The job uses the `Asia/Manila` timezone and sets the MySQL session to UTC+08:00. It processes no more than 50 appointments per run by default. Reminder emails include the appointment date, time, service, available clinic hours/location, and a dashboard link; they do not include appointment concerns or health information.

Configuration is read from environment variables first, then the optional ignored local file `config/reminders.php`. Copy `config/reminders.example.php` to that local filename for XAMPP. Defaults:

| Setting | Default | Description |
| --- | --- | --- |
| `REMINDER_SEND_HOUR` | `17` | Local 24-hour time after which tomorrow's appointments become eligible. |
| `REMINDER_BATCH_LIMIT` | `50` | Maximum appointments processed in one run. |
| `REMINDER_MAX_ATTEMPTS` | `3` | Maximum send attempts for one schedule, including the first attempt. |
| `APP_BASE_URL` | `http://localhost/CTU-E-Clinic-System` | Base URL used to build the `/login.html` dashboard link. Set this to the deployed app URL in production. |
| `REMINDER_CRON_TOKEN` | unset | Required only for the HTTP endpoint. Without it, HTTP execution is disabled. Use a long random value. |

For an existing database, back it up and import `api/migrate_appointment_reminders.sql` through phpMyAdmin. The migration starts with `USE eclinic;` and is safe to re-run. Fresh databases get the table from `api/create_tables.sql`.

#### Windows XAMPP hourly task

Configure Task Scheduler to run hourly, or create the task from Command Prompt with:

```bat
schtasks /Create /SC HOURLY /TN "CTU E-Clinic Reminders" /TR "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\CTU-E-Clinic-System\api\send_reminders.php\""
```

Both paths are quoted for installations in directories containing spaces. Replace the project directory with the actual folder under `htdocs`. The scheduled task runs in CLI mode and does not need `REMINDER_CRON_TOKEN`.

#### Railway or external scheduler

Prefer a Railway Cron Job service scheduled hourly (`0 * * * *`) with start command `php api/send_reminders.php`. Configure the app's mail settings and `APP_BASE_URL` in the deployment environment.

Alternatively, an external scheduler can call `/api/send_reminders.php` with the `X-Cron-Token` request header. Set `REMINDER_CRON_TOKEN` to a long random value in Railway variables. The endpoint never accepts the token in a URL and does not use a student session.

Test without sending or writing reminder records:

```sh
php api/send_reminders.php --dry-run --now="2026-12-07 17:00"
```

The CLI prints eligible schedules and a one-line count summary. Real runs serialize through a MySQL advisory lock; clinic staff can see sent, failed, and no-email statuses in the appointments table. Respect the sending provider's current account-level quotas; the 50-per-run cap does not replace those limits.

## 📋 Features

### For Administrators and Nurses
- Administrators manage student records and password resets and retain full clinic access
- Nurses manage services, appointments, and student queries without student-account management access
- Clinic staff publish services with an ongoing or date-range availability window and optional daily capacity
- Clinic staff assign service, date, and time after a student submits a request
- Chat with students about their queries
- View clinic activity logs and weekly appointment trends

### For Students
- Update personal and medical information
- Request an available service or ask clinic staff for guidance
- Track requests while clinic staff assign appointment dates and times
- View appointment history
- Submit health-related queries
- Chat with clinic personnel and track query status
- Manage account settings

### Design Excellence
- Modern, professional UI design
- Responsive layout for all devices
- Smooth animations and transitions
- Real-time notifications
- Comprehensive form validation
- Accessibility-first approach

## 📁 File Structure

```
CTU-E-Clinic/
├── login.html              # User authentication
├── admin-dashboard.html    # Shared admin/nurse clinic workspace
├── student-dashboard.html  # Student portal
├── style.css               # Professional styling
├── script-enhanced.js      # Enhanced JavaScript with notifications
├── api/create_tables.sql   # Database schema
├── api/migrate_nurse_and_services.sql # Existing database migration
├── XAMPP_SETUP.md          # Local XAMPP setup guide
└── api/                    # Backend APIs
    ├── config.php
    ├── query_messages.php  # Chat message API
    ├── query_messages_helper.php # Legacy query-message migration helper
    ├── login.php
    ├── students.php
    ├── appointments.php
    └── ...
```

## 🔐 Security Features

✓ Password hashing with bcrypt  
✓ SQL injection prevention  
✓ Session-based authentication  
✓ Role-based access control  
✓ Input validation  
✓ CSRF protection ready  

## Railway deployment

For a production Docker deployment on Railway, follow [RAILWAY_DEPLOYMENT.md](./RAILWAY_DEPLOYMENT.md). It includes MySQL variables, schema setup, SMTP configuration, provider keys, health checks, and troubleshooting.

## Render and Filess.io demo deployment

The app can run as a Docker web service on Render and connect to a free shared MySQL database on Filess.io. The free Filess plan currently lists two databases with 10 MB each and five simultaneous connections per database; Filess requires SSL. This is suitable only for a small demo with fictional records. The repository root contains the required `Dockerfile`; it installs PHP's PDO MySQL, cURL, and mbstring extensions and listens on Render's port 10000.

1. Create a shared MySQL 8 database on Filess.io. Record the assigned hostname, port, database name, username, and password. Check the Filess connection details for the CA certificate or the exact TLS instructions.
2. Connect with a MySQL client using Filess's TLS settings, select the created database, and import `api/create_tables.sql`. If the account cannot create databases, omit the script's initial `CREATE DATABASE` and `USE eclinic` statements. The schema seeds a default admin and sample students; keep these fictional and change the admin credentials before sharing the demo.
3. In Render, create a Web Service from this repository and branch, select Docker, and set `/login.html` as the health check path. No custom build or start command is required.
4. In the Render service's Environment settings, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` from Filess. If Filess provides a CA certificate, add it as a Render Secret File (for example `db-ca.pem`) and set `DB_SSL_CA=/etc/secrets/db-ca.pem`. The PDO connection verifies the database certificate when this setting is present; do not disable TLS if Filess requires it.
5. After the first deployment, set `APP_BASE_URL` to the Render service URL. Add SMTP and chatbot provider variables only if those features are needed.

PEM certificates and local secret files are excluded from the Docker build context. Never commit database credentials or use real student or health data in a demo. Filess free databases are small and limited to five simultaneous connections; Render's free web service spins down when idle. Reminder emails need a separate scheduled job and are not required to deploy the web app.

## 🎨 Technology Stack

- **Frontend**: HTML5, CSS3, JavaScript (ES6+)
- **Backend**: PHP 7.4+
- **Database**: MySQL 5.7+
- **Chart Library**: Chart.js
- **UI Framework**: Custom responsive CSS

## 📞 Support

For detailed setup instructions, see `XAMPP_SETUP.md`

### Useful Resources
- XAMPP setup: See XAMPP_SETUP.md
- API Reference: Check api/ directory
- Database Schema: See api/create_tables.sql

## ✨ Latest Updates (v1.0.0)

- Professional dashboard redesign
- Enhanced notification system
- Form validation improvements
- Mobile-responsive design
- Activity tracking
- Weekly statistics chart
- Role-based access control

## 📝 License

This project is for Cebu Technological University use.

---

**Ready to run locally with XAMPP!** For setup instructions, refer to `XAMPP_SETUP.md`.
