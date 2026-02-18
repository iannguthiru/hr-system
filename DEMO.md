# OnePay Staff Portal – Demo Documentation

## 1. Introduction
Welcome to the OnePay Staff Portal demo! This portal streamlines staff management, reporting, and internal communications for organizations. It is designed for HR teams, managers, and staff members to efficiently handle daily operations.

## 2. Live Demo Access & Credentials
- **Demo URL:** _[Add your live demo link here if available]_ 
- **Demo Credentials:**
  - Username: `demo@onepay.com`
  - Password: `demopassword`

## 3. Key Features Overview
- Staff registration and login
- Leave application and approval workflow
- End-of-day (EOD) reporting
- Marketing sheet submissions
- Announcements and notifications
- Audit logs and activity tracking

## 4. Screenshots & Guided Tour
_Include screenshots or GIFs of the main dashboard, leave application, EOD submission, and announcements pages here._

## 5. How to Run the Demo Locally
1. **Requirements:**
   - PHP 7.4+
   - Web server (e.g., Apache, Nginx)
   - File write permissions for the `data/` directory
2. **Setup Steps:**
   - Clone or download the repository
   - Configure your web server to serve the project directory
   - Copy `smtp-config.php.example` to `smtp-config.php` and update with your SMTP details (optional)
   - Run `setup-database.php` and `seed-demo-data.php` to initialize and populate sample data
   - Access the portal via your browser

## 6. Sample Data Details
- The demo includes sample staff accounts, leave requests, EOD reports, and marketing sheets.
- To reset or reseed demo data, re-run `seed-demo-data.php`.

## 7. Demo Limitations & Notes
- Email sending may be disabled or use a test SMTP server
- Some admin features may be restricted in the demo
- Demo data resets periodically or can be manually reseeded

## 8. Feedback & Support
- For issues or feedback, please contact the project maintainer or open an issue in the repository.

---

_This documentation is intended to help you quickly evaluate and test the OnePay Staff Portal. For more details, see the full project documentation or codebase._
