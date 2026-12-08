# TutorAI

**Learn. Practise. Improve.** An AI study app for university and college students: add your courses, upload lecture PDFs, ask an AI Tutor that answers only from your own notes, take practice quizzes, and track your progress. Admins get a one-page console to manage student accounts.

Frontend: HTML, CSS, JavaScript, Bootstrap 5. Backend: plain PHP (PDO) + MySQL/MariaDB. The AI Tutor calls OpenAI from PHP.

## Run it with XAMPP

1. **Start** Apache and MySQL in the XAMPP control panel.
2. **Put the project in `htdocs`:** copy (or clone) this folder to `htdocs/tutorai`
   (macOS: `/Applications/XAMPP/htdocs/tutorai`, Windows: `C:\xampp\htdocs\tutorai`).
   On macOS, Apache runs as another user, so let it save uploads: `chmod 777 /Applications/XAMPP/htdocs/tutorai/uploads`
3. **Create the database:** in phpMyAdmin → *Import* → `db/tutorai_schema.sql`
   (creates the `tutorai` database with 18 tables; re-importing resets it).
   Command line: `mysql -u root < db/tutorai_schema.sql`
4. **Configure:** copy `.env.example` to `.env`. XAMPP's defaults (`root`, empty password) already match.
   For the AI Tutor, set `OPENAI_API_KEY` (and optionally `OPENAI_MODEL`, default `gpt-4o-mini`).
5. **Load the demo data:** `php db/seed.php`
   (already have the database from an earlier version? run `php db/migrate.php` first)
   (macOS XAMPP: `/Applications/XAMPP/bin/php db/seed.php`), or open
   http://localhost/tutorai/db/seed.php from the same computer. Safe to re-run: it resets the demo accounts.
6. Open **http://localhost/tutorai/**

No Apache? From the project folder: `php -S localhost:8080 router.php`, then open http://localhost:8080
(`router.php` blocks `.env` and `uploads/` the way `.htaccess` does under Apache).

### Demo accounts

Password for every account: `Practise2026!`

| Account | Email |
|---|---|
| Student | `maya.chen@university.ca` (courses, lectures and lecture text) |
| Admin (Kareena Zaman) | `owner@tutorai.app` (opens the admin console) |
| Other sample students | e.g. `jordan.okoro@student.example.edu` (two are deactivated, to test the block) |

## What is real and what is still demo

`assets/js/core/config.js → realServices` switches each service between the PHP API and the in-browser mock store.
Rows from the real services are mirrored into the mock store, so the services that are still mock keep working with the same IDs.

| Area | Status |
|---|---|
| Sign in, register, sign out, session check | **Real** (`api/auth.php`): `password_hash` / `password_verify`, `session_regenerate_id`, httponly cookie, deactivated accounts blocked |
| Password reset | **Real** token (only its SHA-256 hash is stored, expires in 30 min, single use). No email server: the link is shown on the page, labelled *Demo: email not configured* (`DEMO_RESET_LINKS=false` turns that off) |
| Profile, change password | **Real** (`api/users.php`) |
| Admin console: stats, user search/filter, activate/deactivate with reason | **Real** (`api/admin.php`); the role is checked in PHP on every action; changes are logged in `admin_actions` |
| Courses | **Real** (`api/courses.php`): owner-only CRUD |
| Lectures, PDF upload | **Real** (`api/lectures.php`): PHP validates the PDF (extension, MIME type, `%PDF-` header, 20 MB) and stores it in `uploads/{userId}/`. PDF.js reads each page's text in the browser and it is saved to `lecture_pages` |
| AI Tutor chat | **Real** (`api/conversations.php`, `api/ai/chat.php`): conversations and messages are stored in MySQL. Replies come from OpenAI using up to 3 matching pages from **that course only** (FULLTEXT search), with citations like *(Lecture 3, p. 6)*. Without an API key, or when OpenAI fails, the chat shows a friendly error with **Retry** |
| Quizzes | **Real** (`api/quizzes.php`): saved quizzes, their lectures and questions (with `lecture_id`, page, topic) are stored in MySQL. The questions are still *written* by the mock generator in the browser; a generated quiz stays a browser draft until you save or start it |
| Attempts and grading | **Real** (`api/attempts.php`): start/resume, autosave, submit. **Graded in PHP** from `questions.correct_answer`, with per-answer results; correct answers and explanations are only sent after submitting; time limits are enforced on the server |
| Progress, mastery, analytics, dashboard, activity | **Real** (`api/analytics.php`, `dashboard.php`, `activity.php`): computed from submitted attempts, each question crediting its own lecture; the AI Tutor's suggestions use the same data |
| Notifications, settings | **Demo**: still in the browser's mock store (`localStorage`) |
| AI summaries, study notes, quiz question writing | **Demo**: mock AI in the browser, using the course's real lecture text |

## Project layout

```
api/            PHP endpoints: auth, users, admin, courses, lectures, quizzes, attempts, analytics,
                dashboard, activity, conversations, ai/chat (+ config, db, helpers, quiz_lib)
db/             tutorai_schema.sql, migrate.php, seed.php, seed-data.json
                (rebuild it from the frontend's mock data with: node db/tools/export-seed.js)
uploads/        uploaded PDFs (not in git, not served)
assets/, pages/ the frontend
```

Every endpoint replies with `{ "success": true, "data": … }` or `{ "success": false, "message": … }` (plus `errors` per field for form validation), and uses prepared statements only.

## Docs

- [Developer guide](docs/GUIDE.md): pages, structure, conventions, data model, grading and analytics
- [API](docs/API.md): the full planned API, with request and response
- [Database schema](db/tutorai_schema.sql): MySQL tables
- [QA report](docs/QA-REPORT.md): what was tested and known limitations
