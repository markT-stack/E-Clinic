# CTU E-Clinic - XAMPP Setup Guide

## Overview
This is a professional E-Clinic website system for Cebu Technological University, featuring role-based access for administrators, nurses, and students.

## System Architecture

### User Roles
1. **Admin** - Full system access, including management of student records and password resets
2. **Nurse** - Manages services, appointment requests, and clinic queries, and can view student profiles from appointment requests; student-account management and password resets remain Admin-only
3. **Student** - Manages their own profile and requests currently published services; clinic staff assign appointment dates and times

### Login Flow
- Users log in via `login.html`
- Upon successful login, they are redirected based on their role:
  - Admin or Nurse → `admin-dashboard.html` (the workspace adapts to the signed-in role)
  - Student → `student-dashboard.html`

## Directory Structure

```
CTU-E-Clinic/
├── login.html                 # Login/Signup page
├── landing.html              # Home page
├── admin-dashboard.html      # Admin dashboard (role=admin)
├── student-dashboard.html    # Student dashboard (role=student)
├── login.css                 # Login styling
├── landing.css               # Landing page styling
├── style.css                 # Dashboard styling (professional design)
├── script-enhanced.js        # Enhanced JavaScript (notifications, validation)
└── api/
    ├── create_tables.sql    # Database table creation script
    ├── migrate_nurse_and_services.sql # Existing database role/service migration
    ├── migrate_query_messages.sql # Existing database chat migration
    ├── migrate_email_notifications.sql # Email delivery log migration
    ├── config.php           # Database configuration
    ├── login.php            # Login API endpoint
    ├── logout.php           # Logout API endpoint
    ├── signup.php           # User signup API endpoint
    ├── students.php         # Student management API
    ├── appointments.php     # Appointment management API
    ├── queries.php          # Student query management API
    ├── query_messages.php   # Student/staff chat API
    ├── query_messages_helper.php # Legacy query-message helper
    └── student_profile.php  # Student profile API
```

## Database Setup

### XAMPP local setup

1. Copy the project into XAMPP's `htdocs` directory.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. In phpMyAdmin (`http://localhost/phpmyadmin`), import `api/create_tables.sql`. It creates the `eclinic` database, tables, and a database-backed admin account.
4. Open `http://localhost/<project-folder>/login.html` through Apache. Do not use `file://` or Live Server when signing in with real accounts.

The seeded admin credentials are username `admin` and password `admin1232026`. Student accounts are created through **Sign Up**, using a student ID already present in the database's `students` table. The signup endpoint stores a password hash in MySQL; the login endpoint verifies it and starts the PHP session used by protected APIs, including the clinic assistant.

For an existing `eclinic` database, import `api/migrate_query_messages.sql` once through phpMyAdmin to add the chat message table. Existing query text and responses are carried into the conversation history when opened. Chat updates use polling while the panel is open; no WebSocket server is required.

### Nurse role, services, and appointment requests

New databases imported from `api/create_tables.sql` include Nurse access and clinic services. For an existing database:

1. Back up the `eclinic` database.
2. Ensure `api/migrate_query_messages.sql` has been run so the `query_messages` table exists.
3. Import `api/migrate_nurse_and_services.sql` once through phpMyAdmin. Do not run this one-time migration a second time.
4. Sign in as Admin, open **Nurse Accounts**, and create a nurse account. Give the initial password privately; the nurse can change it under **Account Settings** after signing in.
5. As Admin or Nurse, publish a clinic service. Services may be always available or limited to a date range; an optional daily capacity limits appointments when staff schedule them.

Students can request a published service or ask clinic staff to help choose one. The request starts as **Pending** without a date or time. Nurses and Admins assign the service, date, and time; appointment scheduling checks the service period and daily capacity.

### Password recovery database setup

New databases imported from `api/create_tables.sql` already include password recovery support. If the `eclinic` database already exists:

1. Back up the database in phpMyAdmin.
2. Select the `eclinic` database and import `api/migrate_password_reset.sql` once.
3. If phpMyAdmin reports an error, stop and check whether either password-reset column or the `password_reset_audit` table already exists before retrying; this migration is intended to run once.

Students request a reset in person. An administrator verifies the student's identity and searches by name or student ID in **Password Resets**. The system emails the temporary password, which expires after one hour and requires a password change before the student can access the portal. Signed-in students can change their password from **Account Settings → Password & Security**.

### Student signup and profile fields

For an existing database, back it up and import `api/migrate_student_signup_fields.sql` once through phpMyAdmin. It adds first name, last name, year level, and shift to student records; the program and section normally use the existing `course` and `section` columns. If the `students` table does not have a `section` column, also import `api/migrate_student_section.sql` (it is safe to re-import). New databases imported from `api/create_tables.sql` already include these fields. Students can edit these details plus contact number and email from **My Information**; existing accounts do not need to be recreated.

## Configuration

### Database Configuration (api/config.php)

`api/config.php` uses these XAMPP defaults:

```text
Host: localhost
Port: 3306
Database: eclinic
Username: root
Password: (empty by default in XAMPP)
```

If you have set a MySQL password or changed the port, update the corresponding values in `api/config.php`. Keep AI provider keys in the local, git-ignored `api/secret.php` file; never add keys to frontend files or commit them.

### Email notifications

The app uses the manually installed PHPMailer files in `api/` and Gmail-compatible SMTP settings in `config/mail.php`. That file is git-ignored; configure it locally and never commit real SMTP credentials. A placeholder template is provided in `config/mail.example.php`.

For an existing database, back it up and import `api/migrate_email_notifications.sql` once through phpMyAdmin. New databases already create the `notifications` table in `api/create_tables.sql`. The existing `users.must_change_password` and `users.password_reset_expires_at` columns are reused; no extra temporary-expiration column is needed.

1. Copy `config/mail.example.php` to `config/mail.php`, then enter your Gmail address and Google app password in the local copy. Enable two-step verification and create an app password; do not use your regular Gmail password.
2. Set `from_email` to the sender address authorized for that SMTP account. The defaults use `smtp.gmail.com`, port `587`, and STARTTLS.
3. Ensure student email addresses are saved under **My Information**.
4. From the project directory, run `C:\xampp\php\php.exe test_mail.php recipient@example.com` to test SMTP with XAMPP's PHP and OpenSSL. Do not expose the test script through a public web server; it only runs from the command line.
5. Test appointment approval/rejection, a staff query reply, and a temporary password reset. The email contains no query text or medical history; keep rejection reasons administrative and do not enter medical details there.

Each event records a `sent` or `failed` attempt in `notifications`. An email delivery failure does not roll back the completed action; staff see a warning in the dashboard and should continue to check the portal.

## Features

### Admin and Nurse Dashboard
✓ View clinic statistics (total students, appointments, queries, today's appointments)  
✓ Admin manages student profiles and resets student passwords
✓ Nurse manages clinic services, appointment requests, and scheduling
✓ Publish services with availability windows and optional daily capacity
✓ View and respond to student queries  
✓ Admin can create nurse accounts and generate student temporary passwords after identity verification
✓ Recent activity log  

### Student Dashboard
✓ Update personal information and medical history  
✓ Request available clinic services without choosing an appointment date or time
✓ View appointment history  
✓ Submit health-related queries  
✓ Track query responses  
✓ Change password from Account Settings → Password & Security  

### Professional UI Features
✓ Responsive design (works on desktop, tablet, mobile)  
✓ Modern color scheme with blue/teal gradient  
✓ Toast notifications for user feedback  
✓ Form validation with helpful error messages  
✓ Smooth animations and transitions  
✓ Status badges for appointments  
✓ Professional typography and spacing  

## Usage Guide

### For Admin Users

1. **Access Dashboard**: Login with admin credentials
2. **Manage Students**:
   - Click "Students Log" in navigation
   - Fill form to add new student
   - Click "Edit" to modify student info
   - Click "Delete" to remove student

3. **Schedule Appointments**:
   - Open **Clinic Services** to publish current services and availability
   - Review a student's pending request under **Appointments**
   - Assign the confirmed service, date, and time

4. **Create Nurse Accounts**:
   - Open **Nurse Accounts**
   - Set a unique username and initial password (at least 12 characters)
   - Give the password to the nurse privately; the nurse should change it after signing in

4. **View Queries**:
   - Check "Student Queries" section
   - View all student submissions
   - Mark as read and provide responses

### For Student Users

1. **Update Profile**:
   - Click "My Information"
   - Enter personal and medical history
   - Click "Save Information"

2. **Schedule Appointment**:
   - Click "My Appointments"
   - Choose an available service or ask the clinic for guidance
   - Submit the request and check back for the nurse-assigned date and time

3. **Submit Query**:
   - Click "My Queries"
   - Select query type and describe issue
   - Click "Submit Query"

## API Endpoints

### Authentication
- `POST /api/login.php` - User login
- `POST /api/logout.php` - User logout
- `POST /api/signup.php` - User registration

### Students
- `GET /api/students.php` - Get all students (admin only)
- `POST /api/students.php` - Add student
- `PUT /api/students.php` - Update student
- `DELETE /api/students.php?id=X` - Delete student

### Appointments
- `GET /api/appointments.php` - Get appointments
- `POST /api/appointments.php` - Student submits a service request
- `PUT /api/appointments.php` - Clinic staff assign or reject a request
- `DELETE /api/appointments.php?id=X` - Student withdraws a pending request; clinic staff can remove appointments
- `GET, POST, PUT /api/clinic_services.php` - List or manage clinic services
- `GET, POST, DELETE /api/nurse_accounts.php` - Admin-only nurse account management

## Local verification

- [ ] Database imported in phpMyAdmin
- [ ] Apache and MySQL are running in XAMPP
- [ ] Site opened from `http://localhost/<project-folder>/login.html`
- [ ] Admin login and student signup tested
- [ ] Nurse account creation and role restrictions tested
- [ ] Service publication and student request workflow tested
- [ ] Staff scheduling and daily service capacity tested
- [ ] Query workflow tested

## Security Notes

⚠️ **Important Security Recommendations:**

1. **Change Default Admin Password** - Change it after the first login
2. **Database** - Set a MySQL password if the local machine is shared
3. **Input Validation** - Validate inputs on the server as well as the client
4. **Password Hashing** - Passwords are hashed using PHP's password hashing functions

## Troubleshooting

### Login Issues
- Verify database connection in `api/config.php`
- Check if admin account exists in users table
- Clear browser cache and try again

### Chart Not Displaying
- Ensure Chart.js library is loaded: `https://cdn.jsdelivr.net/npm/chart.js`
- Check browser console for errors
- Refresh the page

### Appointments Not Showing
- Verify API endpoint is accessible: `api/appointments.php`
- Check database connection
- Ensure user has correct role

### Styling Issues
- Verify `style.css` is in same directory as HTML files
- Clear browser cache (Ctrl+Shift+Del)
- Check that CSS file is loading (F12 Network tab)

## Support

For technical support or issues, please contact:
- Email: support@ctu.edu.ph
- Documentation: See API endpoints section

## Version Info

- Version: 1.0.0 Professional Release
- Last Updated: May 2026
- Compatibility: PHP 7.4+, MySQL 5.7+, Modern Browsers
