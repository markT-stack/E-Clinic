# Deploy CTU E-Clinic to Railway

This application is an Apache/PHP site with a MySQL database. The included Dockerfile installs PHP 8.3, MySQL/PDO support, cURL, and MBstring.

## 1. Prepare credentials

Before deploying:

1. Revoke all API keys, SMTP app passwords, and other secrets that may have been used locally.
2. Generate replacement keys or app passwords.
3. Do not deploy `api/secrets.php` or `config/mail.php`. They are ignored by Git and should remain local.
4. Change the seeded admin password after the first production login.

## 2. Push the repository to GitHub

Push this project to GitHub, or fork it into a repository owned by the deployment account.

## 3. Create the MySQL database

1. Open Railway and create a new project.
2. Select **Add** > **Database** > **MySQL**.
3. Open the MySQL service and copy its connection variables. Railway commonly provides:
   - `MYSQLHOST`
   - `MYSQLPORT`
   - `MYSQLDATABASE`
   - `MYSQLUSER`
   - `MYSQLPASSWORD`

Keep the private host for service-to-service traffic. It is normally available only inside the Railway project.

## 4. Deploy the PHP application

1. In the project, select **Add** > **GitHub Repo**.
2. Select this repository.
3. Railway detects `railway.json` and builds using `Dockerfile`.
4. Open the app service's **Variables** tab.
5. Add these variables and map MySQL values to the database service:

```text
DB_HOST=${{MySQL.MYSQLHOST}}
DB_PORT=${{MySQL.MYSQLPORT}}
DB_NAME=${{MySQL.MYSQLDATABASE}}
DB_USER=${{MySQL.MYSQLUSER}}
DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}
```

Replace `MySQL` if your database service has a different name.

Add the optional variables you need:

```text
GROQ_API_KEY=<replacement Groq key>
GROQ_MODEL=openai/gpt-oss-20b
GEMINI_API_KEY=<replacement Gemini key>
GEMINI_MODEL=gemini-flash-latest
OPENROUTER_API_KEY=
OPENROUTER_MODEL=meta-llama/llama-3.3-70b-instruct:free
OPENAI_API_KEY=
AI_MODEL=gpt-4o-mini
CHATBOT_DEBUG=0
APP_URL=<railway application URL>

SMTP_HOST=smtp.gmail.com
SMTP_PORT=587
SMTP_USERNAME=<Gmail address>
SMTP_PASSWORD=<Google app password>
SMTP_FROM_EMAIL=<authorized sender address>
SMTP_FROM_NAME=CTU E-Clinic
```

Do not set `CHATBOT_DEBUG=1` in production. `.env.example` lists the supported names for reference.

## 5. Import the database schema

For a new database, import `api/create_tables.sql`. This creates the `eclinic` database, tables, and seeded accounts. Railway's MySQL service may already expose a database name such as `railway`, so use one of these approaches:

### Railway CLI

1. Install and authenticate the Railway CLI.
2. Link the project and MySQL service.
3. Run:

```powershell
railway run mysql -h $env:MYSQLHOST -P $env:MYSQLPORT -u $env:MYSQLUSER -p$env:MYSQLPASSWORD $env:MYSQLDATABASE < api/create_tables.sql
```

The SQL script contains `CREATE DATABASE IF NOT EXISTS eclinic` and `USE eclinic`. Ensure `DB_NAME=railway` only if that database should exist, and verify Railway variable mapping before selecting that service database.

### Railway public TCP connection

Alternatively, enable the MySQL public TCP connection, then import with a local MySQL client:

```powershell
mysql --host=<public-host> --port=<public-port> --user=<user> --password <database> < api/create_tables.sql
```

If importing a database script that creates or switches to `eclinic`, confirm the MySQL account can create databases or change `DB_NAME` to `eclinic` and import the tables into that database directly.

## 6. Generate a public domain

1. Open the app service.
2. Select **Settings** > **Networking** > **Public Networking**.
3. Generate a Railway domain.
4. Set `APP_URL` to the generated `https://...` domain.
5. Redeploy after changing variables.

The deployment uses `/login.html` as its health check.

## 7. Verify the deployment

Check all of these after the first deploy:

- [ ] `/login.html` loads over HTTPS.
- [ ] `/api/config.php` does not expose database details in normal use.
- [ ] The seeded admin account can sign in.
- [ ] The default admin password is changed immediately.
- [ ] Student signup works.
- [ ] Nurse role and access restrictions work.
- [ ] Clinic services and appointment scheduling work.
- [ ] Chat and query polling work.
- [ ] SMTP variables send and log email notifications.
- [ ] At least one AI provider key is configured for the chatbot.

To verify database connectivity without exposing credentials, open `/api/login.php` from the browser or use Railway logs. A 500 with `Database connection failed` means one or more `DB_*` variables or the private network mapping are wrong.

## 8. Existing database

For an existing database, back it up, then run only the migrations required by the current schema:

1. `api/migrate_query_messages.sql`
2. `api/migrate_nurse_and_services.sql`
3. `api/migrate_password_reset.sql`
4. `api/migrate_student_signup_fields.sql`
5. `api/migrate_student_section.sql` only if the `students` table lacks `section`
6. `api/migrate_email_notifications.sql`
7. `api/migrate_appointment_reminders.sql`

Import migrations once, in that order when applicable. Do not rerun `create_tables.sql` against populated production data.

## 9. Schedule appointment reminders

1. Create a Railway Cron Job service from the same repository.
2. Set its command to `php api/send_reminders.php` and schedule it hourly.
3. Give the cron service the same `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` variables as the app service, plus the `SMTP_*` settings.
4. Set `APP_BASE_URL` to the public HTTPS application URL. The defaults are `REMINDER_SEND_HOUR=17`, `REMINDER_BATCH_LIMIT=50`, and `REMINDER_MAX_ATTEMPTS=3`.

The CLI Cron Job does not need `REMINDER_CRON_TOKEN`. If using an external HTTP scheduler instead, set a long random `REMINDER_CRON_TOKEN` in Railway variables and send it in the `X-Cron-Token` header when calling `/api/send_reminders.php`. Do not put the token in a URL.

Run `php api/send_reminders.php --dry-run` first. The batch limit is per run, not per day; keep total daily sends within the Gmail account's quota. See [Google's current Gmail sending limits](https://support.google.com/a/answer/166852).

## Railway variables and secrets

Use the app service variables for secrets. Railway variables are not exposed to the browser unless your code explicitly sends them. Keep provider and SMTP credentials server-side only.

The application reads database credentials from `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD`. It reads SMTP credentials from `SMTP_*` variables. Provider keys are read by `api/chatbot.php` through `GEMINI_API_KEY`, `GROQ_API_KEY`, `OPENROUTER_API_KEY`, or `OPENAI_API_KEY`.

## Troubleshooting

### 500 database connection failed

- Confirm variable names are exactly `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD`.
- Confirm the app and MySQL services are in the same Railway project.
- Use the private MySQL host, not a localhost or public host, inside Railway.
- Confirm the database was imported and its name matches `DB_NAME`.

### Login/session problems

- Confirm both HTTP and API requests use the generated `https://` domain.
- Do not mix Railway and custom-domain URLs.
- Redeploy after changing proxy or HTTPS variables.
- The application recognizes Railway's `X-Forwarded-Proto` header for secure PHP sessions.

### Build fails

- Confirm Railway is building from the repository root.
- Confirm `Dockerfile` and `railway.json` are in the repository root.
- Review the build log for missing apt packages or PHP extensions. The Dockerfile expects `pdo_mysql`, `curl`, and `mbstring`.

### Chatbot returns 503

- Set at least one provider key on the app service.
- Set `CHATBOT_DEBUG=0` for normal production responses.
- Use Railway logs to diagnose provider/model failures.
- Do not place keys in HTML or JavaScript.

### Email is not delivered

- Use a Gmail app password, not the account password.
- Set all `SMTP_*` variables on the app service.
- Confirm `SMTP_FROM_EMAIL` is authorized for the SMTP account.
- Railway logs may contain delivery errors, but provider credentials are never returned to the browser.
