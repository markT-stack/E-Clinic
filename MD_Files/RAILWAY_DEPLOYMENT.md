# Railway deployment

This repository is a PHP/Apache application. Railway builds it with the root
`Dockerfile`, which listens on port `10000`; the `railway.json` file configures
the Dockerfile builder and `/login.html` deployment health check.

> **Before using real records:** This app stores student and health information.
> Get the university's approval for the hosting provider, access controls,
> retention, backups, and applicable privacy requirements first. Start with
> fictional data only. The schema seeds a default admin account and sample
> students; change the admin credentials and remove or replace all sample data
> before making the app available to users.

## 1. Prepare the repository

1. Commit and push the project to a GitHub repository you can connect to
   Railway. The root `Dockerfile` and `railway.json` are already configured.
2. Do not commit `api/secrets.php`, `config/mail.php`,
   `config/reminders.php`, database passwords, API keys, or SMTP credentials.
   The Docker build excludes local secret/config files; configure production
   values as Railway service variables instead.
3. If any API keys in a local secrets file have been shared or exposed, revoke
   them with their providers and create replacement keys.

## 2. Create the Railway project and database

1. Sign in to [Railway](https://railway.com), create a project, and choose
   **Deploy from GitHub repo**. Select this repository and the branch to deploy.
2. In the project canvas, choose **New → Database → MySQL**. Wait for the
   database service to finish deploying.
3. Keep the database private. The web service and any cron service in the same
   Railway project can connect through Railway's private network.

## 3. Import the initial schema

The app's schema is in `api/create_tables.sql`. Railway's MySQL service provides
an existing database name in `MYSQLDATABASE`; import the tables into that
database so it matches the app configuration.

One secure option is to use Railway's SSH tunnel and a MySQL GUI:

1. Install and log in to the [Railway CLI](https://docs.railway.com/cli).
   From a terminal, link it to this project and environment:

   ```sh
   railway login
   railway link
   ```

2. Start a tunnel in a terminal and leave it running:

   ```sh
   railway connect MySQL --tunnel-only
   ```

   Replace `MySQL` with the exact database service name if you renamed it.
   The CLI prints the local port and database connection details.
3. In a MySQL client such as DBeaver, connect to `127.0.0.1` using the local
   port and credentials printed by the CLI. Select the database named by
   `MYSQLDATABASE`.
4. Make a **local, uncommitted copy** of `api/create_tables.sql`. In that copy,
   remove the initial `CREATE DATABASE IF NOT EXISTS eclinic;` statement and
   replace `USE eclinic;` with `USE <the MYSQLDATABASE value>;`. Run the edited
   script in the GUI client, then close the connection and stop the tunnel.

Do not run the schema script against an existing production database without
reviewing it first. It creates tables and seeds the default admin and sample
student records; it is intended for a fresh demo database.

## 4. Configure and deploy the web service

Open the PHP app service's **Variables** tab and add these values. In the
examples below, the database service is named `MySQL`; if yours has another
name, use that exact service name in each Railway reference.

| Variable | Value |
| --- | --- |
| `DB_HOST` | `${{ MySQL.MYSQLHOST }}` |
| `DB_PORT` | `${{ MySQL.MYSQLPORT }}` |
| `DB_NAME` | `${{ MySQL.MYSQLDATABASE }}` |
| `DB_USER` | `${{ MySQL.MYSQLUSER }}` |
| `DB_PASSWORD` | `${{ MySQL.MYSQLPASSWORD }}` |
| `PORT` | `10000` |

`PORT=10000` matches Apache's configured listen port. In the app service's
**Settings → Networking → Public Networking**, set the target port to `10000`
and generate a Railway domain. The explicit `PORT` value also lets Railway's
deployment health check probe the correct port.

Railway will build and deploy from the connected branch. The configured
health-check path is `/login.html`; a successful deployment should return that
page with an HTTP 2xx status.

After generating the domain, set:

| Variable | Value |
| --- | --- |
| `APP_BASE_URL` | `https://<your-generated-domain>` |

Use the actual domain Railway generated, without a trailing slash. This is used
to create links in reminder emails.

### Optional service integrations

Set these only if you intend to use the related features. Add secrets through
Railway's Variables UI; never paste them into source code.

**AI assistant**

- `GEMINI_API_KEY` and/or `GROQ_API_KEY` from the provider account.
- Optionally set `GEMINI_MODEL` or `GROQ_MODEL` if you need a specific model.
- Do not set `CHATBOT_DEBUG=1` in production.

**Email and appointment reminders**

- `SMTP_HOST` (for example `smtp.gmail.com`)
- `SMTP_PORT` (usually `587`)
- `SMTP_USERNAME`
- `SMTP_PASSWORD` (use a provider app password where applicable)
- `SMTP_FROM_EMAIL`
- Optionally `SMTP_FROM_NAME`

Mail is optional for deploying the web app, but notification and reminder emails
will not send until a working SMTP account is configured.

## 5. Verify the deployment

1. In Railway, check the app service's deployment logs for a successful build
   and active deployment.
2. Open the generated HTTPS domain and confirm the login page loads.
3. Sign in with the seeded admin account once, immediately change its
   credentials, and verify that the dashboard loads.
4. If the app reports a database connection error, check that the database is
   deployed and that `DB_*` values reference its service variables and selected
   database name. Do not put database credentials in a public URL or source
   file.
5. Test signup and a basic clinic workflow using fictional test records before
   inviting anyone.

## 6. Optional hourly reminder job

Only configure this after the app, database, and SMTP settings work:

1. Add a second service from the same GitHub repository and branch.
2. Use the same Dockerfile build and set its start command to:

   ```sh
   php api/send_reminders.php
   ```

3. Give this service the same `DB_*`, `SMTP_*`, and `APP_BASE_URL` variables as
   the web service. Set any desired reminder options such as
   `REMINDER_SEND_HOUR`, `REMINDER_BATCH_LIMIT`, and `REMINDER_MAX_ATTEMPTS`.
4. In the cron service's settings, set the cron schedule to `0 * * * *`
   (hourly; Railway schedules cron jobs in UTC). The script applies the
   `Asia/Manila` timezone internally. A CLI cron service does not need a public
   domain or `REMINDER_CRON_TOKEN`.

Railway cron services must finish and exit. Check each run in that service's
deployment logs. The hourly job processes only eligible appointments and uses
the existing MySQL lock to prevent overlapping runs.

## Troubleshooting

- **Health check fails:** Confirm the app service has `PORT=10000`, the public
  networking target port is `10000`, and `/login.html` returns HTTP 2xx.
- **Database connection fails:** Confirm the app and MySQL services are in the
  same project/environment and that all five `DB_*` references point to the
  correct MySQL service. Confirm the schema was imported into `MYSQLDATABASE`.
- **Chatbot says no key is configured:** Add a provider key as a Railway
  variable and redeploy. The local ignored `api/secrets.php` is not included in
  the image.
- **Email does not send:** Check SMTP host, port, username, app password, and
  sender address in the app service variables. Review service logs without
  printing secret values.

## Official Railway references

- [Dockerfile builds](https://docs.railway.com/builds/dockerfiles)
- [MySQL database](https://docs.railway.com/databases/mysql)
- [Railway variables and service references](https://docs.railway.com/variables)
- [Railway CLI database tunnel](https://docs.railway.com/cli/connect)
- [Public networking and domains](https://docs.railway.com/networking/public-networking)
- [Deployment health checks](https://docs.railway.com/deployments/healthchecks)
- [Cron jobs and UTC schedules](https://docs.railway.com/cron-jobs)
