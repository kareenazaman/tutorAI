# TutorAI

**Learn. Practise. Improve.** TutorAI is a study app for university and college students. Students add their courses and upload lecture PDFs. They can ask an AI Tutor that answers only from their own notes, take practice quizzes, and track their progress. Admins get a console to manage student accounts and platform settings.

---

## 1. How the application was developed

TutorAI was built in stages. Each stage was finished and tested before the next one started.

1. **Frontend design system.** A small design system came first: colour tokens (lavender, powder, sage, butter, pink, peach), typography (Inter + DM Serif Display), spacing and components such as cards, buttons, form fields, segmented tabs, toasts, empty states and skeletons. It is built on Bootstrap 5 and documented on `pages/styleguide.html`.
2. **Pages.** All the pages were built with HTML, CSS and JavaScript on top of the design system: sign-in and registration, dashboard, courses, lecture upload, lecture viewer, AI Tutor, quizzes, progress, profile, settings and the admin console. They share one app shell (sidebar, top bar, notification bell).
3. **Mock data in the browser.** Before there was a server, every page talked to a mock store kept in the browser's `localStorage`. It is built from `assets/js/data/mock-data.js` and `assets/js/data/lecture-content.js`, and it is served through `assets/js/services/api.js`, with `mock-ai.js` (demo AI) and `quiz-engine.js` (quiz grading rules). It used the same request and response shapes as the PHP API. This let the whole app be designed and tested end to end first.
4. **PHP + MySQL.** The mock services were then replaced one by one with plain PHP (PDO, prepared statements) and a MySQL/MariaDB database. In `assets/js/core/config.js`, `realServices` switches each service between the PHP API and the mock. Every flag is now `true`, so every service calls PHP. (`useMockData` is still `true` in that file. That flag only enables the mock store as a fallback and as a cache. See section 3.) The covered areas are:
   - authentication and sessions
   - profile
   - admin
   - courses
   - lectures and PDF upload
   - quizzes and server-side grading
   - attempts
   - analytics and dashboard
   - settings
   - notifications
   - account export and delete
5. **OpenAI.** There is no separate AI server. The AI features are called from PHP (`api/ai/chat.php`, `api/ai/quiz.php`, `api/ai/study.php`, using `curl` in `api/ai/lib.php`), so the API key never reaches the browser. They are the AI Tutor chat, quiz writing, lecture summaries and study notes. They use only the student's own lecture pages for that course. The chat finds pages with a MySQL FULLTEXT search, and answers cite their sources by lecture and page.
6. **Part 3 requirements.** These were added at the end:
   - Every table has a single-column ID, `created_at` and `created_by`.
   - An `admin_settings` table and an Admin settings section.
   - Notifications stored in MySQL.
   - A real "Remember me" cookie backed by `remember_tokens`.

**AI-assisted development.** I developed the project with the help of an AI coding assistant (Claude). I described each feature and its rules, and the assistant proposed and wrote code. I reviewed every change and tested it in the browser and with the database myself, checking:

- the browser console and PHP logs for errors
- the database contents
- that one user cannot see another user's data

Then I committed each stage to Git.

---

## 2. Database structure

The database is called `tutorai` (InnoDB, `utf8mb4`). It is created by [`db/tutorai_schema.sql`](db/tutorai_schema.sql).

**Rules that apply to every table:**

- a **single-column primary key**
- `created_at DATETIME(3)`
- `created_by INT UNSIGNED NULL`, a foreign key to `users.user_id` with **ON DELETE SET NULL**. It holds the user who created the row:
  - the signed-in user, for normal actions
  - the user themselves, for self-registration
  - the admin, for seed data

Tables that used to have a two-column key now have an `id` primary key, and the old pair is kept as a `UNIQUE` key. You can check all of this with [`db/verify-schema.sql`](db/verify-schema.sql).

Key legend: **PK** primary key · **FK** foreign key · **UQ** unique.

### Relationship diagram

```
users ─┬─< password_resets          (user_id)
       ├─< remember_tokens          (user_id)
       ├─< user_settings            (user_id)
       ├─< notifications            (user_id)
       ├─< activity_log             (user_id) >── courses (course_id, optional)
       ├─< admin_actions            (user_id = target, admin_id = admin)
       ├─< courses ─┬─< lectures ─┬─< lecture_pages
       │            │             ├─── lecture_summaries (1 per lecture)
       │            │             └─── lecture_notes     (1 per lecture)
       │            ├─< conversations ─< messages
       │            │      (lecture_id optional → lectures)
       │            └─< quizzes ─┬─< quiz_lectures >── lectures
       │                         ├─< questions        (lecture_id → lectures)
       │                         └─< attempts ─< attempt_answers >── questions
       ├─< quizzes / attempts / conversations (user_id: owner)
       └─< every table . created_by          (ON DELETE SET NULL)

admin_settings   (stand-alone key/value table; created_by → users)

─<  one-to-many        ───  one-to-one
```

Deleting a user cascades to everything that user owns: courses, lectures, quizzes, attempts, chats, settings, notifications and tokens. Deleting a course cascades to its lectures, quizzes and conversations.

### Tables

#### `users`: accounts (students and admins)

| Column | Type | Key / notes |
|---|---|---|
| user_id | INT UNSIGNED AUTO_INCREMENT | **PK** (starts at 1001) |
| role | ENUM('student','admin') | default student |
| first_name, last_name | VARCHAR(60) | |
| email | VARCHAR(254) | **UQ** |
| password_hash | VARCHAR(255) | `password_hash()` (bcrypt) |
| institution, program | VARCHAR(120) | |
| year_of_study | TINYINT UNSIGNED NULL | |
| bio | VARCHAR(280) | |
| avatar_url | VARCHAR(500) NULL | |
| title | VARCHAR(80) NULL | e.g. "Platform Owner" |
| avatar_color | ENUM(6 colours) | |
| status | ENUM('active','deactivated') | |
| status_changed_at, last_login_at | DATETIME(3) NULL | |
| created_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users.user_id (self-reference) |

#### `password_resets`: forgot-password tokens

| Column | Type | Key / notes |
|---|---|---|
| reset_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| reset_token_hash | CHAR(64) | **UQ**, SHA-256 of the token (the raw token is never stored) |
| expires_at | DATETIME(3) | 30 minutes |
| used_at | DATETIME(3) NULL | single use |
| created_at, created_by | | created_by **FK** → users |

#### `remember_tokens`: "Remember me" sign-ins

| Column | Type | Key / notes |
|---|---|---|
| id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| selector | CHAR(24) | **UQ**, the public half of the cookie, used to find the row |
| token_hash | CHAR(64) | SHA-256 of the secret half (the validator is never stored) |
| expires_at | DATETIME(3) | 30 days |
| last_used_at | DATETIME(3) NULL | |
| created_at, created_by | | created_by **FK** → users |

#### `user_settings`: per-user preferences (weekly goal, notification switches, reduced motion)

| Column | Type | Key / notes |
|---|---|---|
| id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| setting_name | VARCHAR(100) | **UQ** (user_id, setting_name) |
| setting_value | TEXT NULL | |
| updated_at, created_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

#### `admin_settings`: platform settings edited by admins

| Column | Type | Key / notes |
|---|---|---|
| setting_id | INT UNSIGNED AI | **PK** |
| setting_key | VARCHAR(60) | **UQ** |
| setting_value | TEXT | |
| description | VARCHAR(255) | |
| created_at, updated_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

The app ships with these settings:

| Setting | Default | What it controls |
|---|---|---|
| `max_upload_mb` | 20 | upload size limit |
| `allowed_file_types` | pdf | accepted upload types |
| `default_quiz_questions` | 10 | preselected number of questions on a new quiz |
| `ai_enabled` | 1 | when 0, every AI endpoint returns 503 |
| `registration_open` | 1 | when 0, registration returns 403 |
| `maintenance_message` | empty | when not empty, shown as a banner on every page |

#### `admin_actions`: log of account activations and deactivations

| Column | Type | Key / notes |
|---|---|---|
| action_id | INT UNSIGNED AI | **PK** |
| admin_id | INT UNSIGNED NULL | **FK** → users (SET NULL) |
| user_id | INT UNSIGNED | **FK** → users (CASCADE), the affected student |
| action | ENUM('activate','deactivate') | |
| from_status, to_status | ENUM('active','deactivated') | |
| reason | VARCHAR(300) | required |
| created_at, created_by | | created_by **FK** → users |

#### `notifications`: the bell in the top bar

| Column | Type | Key / notes |
|---|---|---|
| notification_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| type | ENUM('lecture','quiz','progress','reminder','system') | |
| title | VARCHAR(120) | |
| message | VARCHAR(300) | |
| link | VARCHAR(300) NULL | |
| is_read | TINYINT(1) | |
| created_at, created_by | | created_by **FK** → users |

Notifications are created when a lecture is ready, when a quiz is submitted, and when an admin deactivates or reactivates an account.

#### `activity_log`: recent activity on the dashboard

| Column | Type | Key / notes |
|---|---|---|
| activity_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| type | ENUM(course_created, lecture_uploaded, quiz_submitted, …) | |
| course_id | INT UNSIGNED NULL | **FK** → courses (SET NULL) |
| ref_id | VARCHAR(20) NULL | e.g. `qz_4002` |
| title | VARCHAR(200) | |
| created_at, created_by | | created_by **FK** → users |

#### `courses`

| Column | Type | Key / notes |
|---|---|---|
| course_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE), the owner |
| code | VARCHAR(20) | **UQ** (user_id, code) |
| title, instructor | VARCHAR(120) | |
| term | VARCHAR(40) | |
| color | ENUM(6 colours) | |
| description | VARCHAR(500) | |
| status | ENUM('active','archived') | |
| created_at, last_accessed_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

#### `lectures`: uploaded PDFs

| Column | Type | Key / notes |
|---|---|---|
| lecture_id | INT UNSIGNED AI | **PK** |
| course_id | INT UNSIGNED | **FK** → courses (CASCADE) |
| title | VARCHAR(150) | |
| lecture_number | SMALLINT UNSIGNED NULL | |
| topic | VARCHAR(120) | |
| description | VARCHAR(500) | |
| file_name | VARCHAR(255) | |
| file_size_kb | INT UNSIGNED | |
| storage_path | VARCHAR(500) | under `uploads/`, never a public URL |
| page_count | SMALLINT UNSIGNED NULL | |
| status | ENUM('uploading','extracting','processing','ready','failed') | |
| failure_reason | VARCHAR(255) NULL | |
| uploaded_at, created_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

#### `lecture_pages`: extracted text of each PDF page (what the AI searches and cites)

| Column | Type | Key / notes |
|---|---|---|
| id | INT UNSIGNED AI | **PK** |
| lecture_id | INT UNSIGNED | **FK** → lectures (CASCADE) |
| page_number | SMALLINT UNSIGNED | **UQ** (lecture_id, page_number) |
| heading | VARCHAR(200) | |
| body | MEDIUMTEXT | **FULLTEXT** (heading, body) |
| created_at, created_by | | created_by **FK** → users |

#### `lecture_summaries` and `lecture_notes`: AI summary and study notes (one of each per lecture)

| Column | Type | Key / notes |
|---|---|---|
| summary_id / notes_id | INT UNSIGNED AI | **PK** |
| lecture_id | INT UNSIGNED | **UQ**, **FK** → lectures (CASCADE) |
| content | MEDIUMTEXT | Markdown |
| sources | JSON | `[{lectureId, page, snippet}]` |
| model | VARCHAR(60) NULL | OpenAI model, or `demo` |
| created_at, created_by | | created_by **FK** → users |

#### `conversations`: AI Tutor chats

| Column | Type | Key / notes |
|---|---|---|
| conversation_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| course_id | INT UNSIGNED | **FK** → courses (CASCADE) |
| lecture_id | INT UNSIGNED NULL | **FK** → lectures (SET NULL) |
| title | VARCHAR(255) | |
| created_at, updated_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

#### `messages`

| Column | Type | Key / notes |
|---|---|---|
| message_id | INT UNSIGNED AI | **PK** |
| conversation_id | INT UNSIGNED | **FK** → conversations (CASCADE) |
| sender_type | ENUM('user','assistant') | |
| message_content | MEDIUMTEXT | Markdown |
| sources | JSON NULL | cited pages |
| context | JSON NULL | learner data used |
| status | ENUM('complete','stopped','error') | |
| created_at, created_by | | created_by **FK** → users |

#### `quizzes`

| Column | Type | Key / notes |
|---|---|---|
| quiz_id | INT UNSIGNED AI | **PK** |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| course_id | INT UNSIGNED | **FK** → courses (CASCADE) |
| quiz_title | VARCHAR(255) | |
| description | TEXT NULL | |
| source | ENUM('ai','lecture','weak-topics','retry') | |
| difficulty | ENUM('easy','medium','hard','mixed') | |
| include_explanations | TINYINT(1) | |
| time_limit_min | SMALLINT UNSIGNED NULL | |
| status | ENUM('draft','ready') | draft = preview, not saved yet |
| created_at, created_by | | created_by **FK** → users |

#### `quiz_lectures`: which lectures a quiz covers (many-to-many)

| Column | Type | Key / notes |
|---|---|---|
| id | INT UNSIGNED AI | **PK** |
| quiz_id | INT UNSIGNED | **FK** → quizzes (CASCADE); **UQ** (quiz_id, lecture_id) |
| lecture_id | INT UNSIGNED | **FK** → lectures (CASCADE) |
| created_at, created_by | | created_by **FK** → users |

#### `questions`

| Column | Type | Key / notes |
|---|---|---|
| question_id | INT UNSIGNED AI | **PK** |
| quiz_id | INT UNSIGNED | **FK** → quizzes (CASCADE) |
| position | SMALLINT UNSIGNED | **UQ** (quiz_id, position) |
| question_type | ENUM('mcq','multi','true_false','short') | |
| question_text | TEXT | |
| options_json | JSON NULL | |
| correct_answer | JSON | never sent to the browser before you submit |
| explanation | TEXT NULL | |
| lecture_id | INT UNSIGNED NULL | **FK** → lectures (SET NULL) |
| page_number | SMALLINT UNSIGNED NULL | |
| topic | VARCHAR(120) | |
| difficulty | ENUM('easy','medium','hard') | |
| points | DECIMAL(6,2) | |
| created_at, created_by | | created_by **FK** → users |

#### `attempts`

| Column | Type | Key / notes |
|---|---|---|
| attempt_id | INT UNSIGNED AI | **PK** |
| quiz_id | INT UNSIGNED | **FK** → quizzes (CASCADE) |
| user_id | INT UNSIGNED | **FK** → users (CASCADE) |
| status | ENUM('in_progress','submitted') | |
| current_index | SMALLINT UNSIGNED | for resuming a quiz |
| flagged, question_order | JSON NULL | |
| shuffle_options, timed_out | TINYINT(1) | |
| score, total | DECIMAL(8,2) NULL | graded in PHP |
| percent | DECIMAL(5,2) NULL | |
| started_at, submitted_at, results_viewed_at | DATETIME(3) | |
| created_at, created_by | | created_by **FK** → users |

#### `attempt_answers`

| Column | Type | Key / notes |
|---|---|---|
| id | INT UNSIGNED AI | **PK** |
| attempt_id | INT UNSIGNED | **FK** → attempts (CASCADE); **UQ** (attempt_id, question_id) |
| question_id | INT UNSIGNED | **FK** → questions (CASCADE) |
| selected_answer | JSON NULL | |
| is_correct | TINYINT(1) NULL | |
| points_awarded | DECIMAL(6,2) | |
| feedback | TEXT NULL | |
| answered_at, created_at | DATETIME(3) | |
| created_by | INT UNSIGNED NULL | **FK** → users |

---

## 3. Structure of the web pages

Every URL below is relative to **http://localhost/tutorai/**.

**How the pages work.** Each page is a static HTML file with its own script in `assets/js/pages/`. The script never calls `fetch` itself. It calls `TutorAI.api.<service>.<method>()` in `assets/js/services/api.js`, which sends the request (with the session cookie) to a PHP file such as `api/courses.php?action=list`. Every PHP endpoint checks the session and who owns the data.

**What the mock store is still used for.** `useMockData` is `true` in `config.js`. With it, `api.js` also copies the PHP results (user, courses, lectures and so on) into the mock store in `localStorage`, so any code that still reads that store sees the same data. It never replaces a PHP call whose `realServices` flag is `true`. When the server has no OpenAI key, quiz writing, summaries and study notes use the demo generator in the browser (`mock-ai.js`). The result is then saved to MySQL, and the page marks it "Demo response". The "Describe the quiz you want" box on Create a quiz is read by a rule-based parser in the browser (`mock-ai.js`), not by OpenAI.

**What every signed-in page shares.** The app shell gives every signed-in page:

- a session check (`users`)
- the notification bell (`notifications`)
- the maintenance banner (`admin_settings`)

| Page | URL | Purpose | Tables used |
|---|---|---|---|
| Home | `index.html` | Development launcher: a list of links to every page (no sign-in check) | none |
| Sign in | `pages/auth/login.html` | Email and password sign-in, with "Remember me" | users, remember_tokens, user_settings |
| Create account | `pages/auth/register.html` | Student registration (refused when registration is closed) | users, admin_settings |
| Forgot password | `pages/auth/forgot-password.html` | Requests a reset link | users, password_resets |
| Reset password | `pages/auth/reset-password.html` | Sets a new password from the link | password_resets, users, remember_tokens |
| Dashboard | `pages/student/dashboard.html` | Overview: courses, progress, recent activity, suggested next steps | courses, lectures, quizzes, attempts, activity_log |
| My Courses | `pages/student/courses.html` | List, create, edit and archive courses | courses, lectures, quizzes, attempts |
| Course | `pages/student/course.html?id=crs_…` | One course, with tabs for its lectures, quizzes, progress and AI Tutor | courses, lectures, quizzes, attempts, attempt_answers, questions, conversations, messages |
| Upload lecture | `pages/student/course-upload.html?id=crs_…` | Uploads a PDF; its text is extracted page by page | lectures, lecture_pages, courses, admin_settings, notifications, activity_log |
| Lecture | `pages/student/lecture.html?id=lec_…` | PDF viewer plus AI Summary and Study notes tabs | lectures, lecture_pages, lecture_summaries, lecture_notes, admin_settings |
| AI Tutor | `pages/student/ai-tutor.html` | Chat that answers from one course's lectures, with numbered sources | conversations, messages, courses, lectures, lecture_pages, admin_settings |
| Quizzes | `pages/student/quizzes.html` | All quizzes, their scores and retries | quizzes, quiz_lectures, attempts, courses |
| Create a quiz | `pages/student/quiz-create.html` | Choose lectures, difficulty and number of questions; AI writes the quiz | quizzes, quiz_lectures, questions, lectures, lecture_pages, admin_settings |
| Take a quiz | `pages/student/quiz-attempt.html?id=qz_…` | Answer questions with autosave and an optional timer, then submit (graded in PHP) | attempts, attempt_answers, questions, notifications, activity_log |
| Quiz results | `pages/student/quiz-results.html?attempt=att_…` | Score, the correct answers and explanations, weak topics | attempts, attempt_answers, questions, quizzes |
| My Progress | `pages/student/progress.html` | Charts of progress, average score and weak topics per course | attempts, attempt_answers, questions, lectures, courses, quizzes |
| My Profile | `pages/student/profile.html` | Edit your name, email, school and bio; change your password | users, remember_tokens |
| Settings | `pages/student/settings.html` | Notifications, weekly goal and reduced motion; download my data; delete account | user_settings, plus every table you own (export and delete) |
| Admin Dashboard | `pages/admin/dashboard.html` | Admin only: stats, user search, activate or deactivate with a reason, **Admin settings** (`#settings`) | users, admin_actions, admin_settings, notifications, remember_tokens, courses, lectures, attempts |
| Page not found | `pages/404.html` | Friendly 404 | none |
| Design system | `pages/styleguide.html` | Reference for colours and components (development) | none |
| Page template | `pages/_template.html` | Starting point for a new page (development; not linked from the app) | none |

The PHP endpoints are in `api/`. Each file handles several actions, chosen with `?action=` (for example `api/courses.php?action=list`). The full list of actions, with requests and responses, is in [`docs/API.md`](docs/API.md).

- `auth.php`, `users.php`, `account.php`
- `admin.php`, `app.php`, `settings.php`
- `courses.php`, `lectures.php`
- `quizzes.php`, `attempts.php`
- `analytics.php`, `dashboard.php`, `activity.php`
- `notifications.php`, `conversations.php`
- `ai/chat.php`, `ai/quiz.php`, `ai/study.php`

They share `config.php`, `db.php`, `helpers.php`, `quiz_lib.php`, `tutor_lib.php` and `ai/lib.php`. Every endpoint replies with `{ "success": true, "data": … }` or `{ "success": false, "message": …, "errors": … }`.

**Frontend folders.** `pages/` (HTML), `assets/css/` (`tokens.css`, `base.css`, `layout.css`, `components.css`, `pages.css`, imported by `main.css`), `assets/js/core/` (config, auth guard, app shell, validation, Markdown), `assets/js/components/` (sidebar, top bar, UI helpers, the AI chat), `assets/js/pages/` (one script per page), `assets/js/services/` (`api.js`, plus the demo `mock-ai.js` and `quiz-engine.js`) and `assets/js/data/` (mock sample data).

---

## 4. Tools and languages

| Tool / language | Used for |
|---|---|
| **HTML5** | Page structure, accessible markup (labels, landmarks, ARIA live regions) |
| **CSS3** | Design system (custom properties for colours, spacing and type), page styles in `assets/css/` |
| **JavaScript** (vanilla, ES2020, no build step) | All page logic, the API client (`assets/js/services/api.js`), form validation |
| **Bootstrap 5.3.3** | Grid, form controls, dropdowns, modals |
| **Google Fonts** (Inter, DM Serif Display) | Typography |
| **Lucide 1.73** | Icons |
| **Chart.js 4.4** | Progress and score charts |
| **PDF.js 3.11** | Displaying lecture PDFs and extracting their text page by page in the browser |
| **marked 12**, **DOMPurify 3**, **KaTeX 0.16** (+ highlight.js 11.9) | Rendering the AI's Markdown answers safely, with maths and code |
| **PHP 8** (PDO, with the `pdo_mysql`, `curl`, `mbstring` and `fileinfo` extensions) | The API: sessions, validation, prepared statements, file uploads, grading, OpenAI calls |
| **MySQL / MariaDB** | The database (InnoDB, foreign keys, FULLTEXT search) |
| **XAMPP** | Local Apache + PHP + MariaDB server |
| **Python 3** (`dev-server.py`, optional) | A static file server for working on the frontend only. It does not run PHP. |
| **OpenAI Chat Completions API** (`gpt-4o-mini` by default, changed with `OPENAI_MODEL`) | AI Tutor answers, quiz questions, summaries and study notes. Called from PHP with `curl`. |
| **Git / GitHub** | Version control: one commit for each feature or step |

---

## 5. Setup and deployment

### Install and run with XAMPP

1. **Install XAMPP** (PHP 8 or newer; the `pdo_mysql`, `curl`, `mbstring` and `fileinfo` extensions must be on, which is the XAMPP default) from apachefriends.org, then start **Apache** and **MySQL** in the XAMPP control panel.
2. **Copy the project** into `htdocs/tutorai`:
   - macOS: `/Applications/XAMPP/htdocs/tutorai`
   - Windows: `C:\xampp\htdocs\tutorai`
3. **Import the schema.** Use either:
   - phpMyAdmin (http://localhost/phpmyadmin) → *Import* → `db/tutorai_schema.sql`
   - the command line: `mysql -u root < db/tutorai_schema.sql`

   This creates the `tutorai` database (the name is fixed in the file), all its tables, and the default admin settings. Re-importing it drops and recreates every TutorAI table, so it resets everything.
   *Already have an older TutorAI database?* Do step 4 first, then run `php db/migrate.php` instead of importing. It adds missing columns and tables in place and is safe to run more than once. It reads the database settings from `.env`.
4. **Create `.env`.** Copy `.env.example` to `.env` in the project folder. It holds `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DEMO_RESET_LINKS` and the two OpenAI settings. XAMPP's defaults (`root`, empty password, database `tutorai`) already match, so you only need to edit it if your database differs. `php db/seed.php` and every page's API calls read it.
   - *Optional:* put your own OpenAI key in `OPENAI_API_KEY` (and `OPENAI_MODEL` if you want a different model; the default is `gpt-4o-mini`).
   - The key stays in PHP and is never sent to the browser. `.env` is not committed to Git.
   - Without a key, the chat shows a friendly "couldn't answer" message. Quiz writing, summaries and notes fall back to a built-in demo generator in the browser (marked *Demo response*).
5. **Load the demo data:** `php db/seed.php`
   - On macOS XAMPP: `/Applications/XAMPP/bin/php db/seed.php`
   - Or open http://localhost/tutorai/db/seed.php from the same computer.

   Run it after the schema import (it needs the tables). It reads `db/seed-data.json`, then deletes and re-inserts the demo accounts and their data. Without it the database has no admin account (registration only creates students) and no sample data.
6. **Let Apache save uploads.** PHP creates `uploads/<user id>/` itself (and `uploads/.htaccess` blocks direct downloads), but the `uploads` folder must be writable by the web server. On macOS and Linux, Apache runs as a different user, so run:
   `chmod 777 /Applications/XAMPP/htdocs/tutorai/uploads`
7. **Open http://localhost/tutorai/**

No Apache? From the project folder, run `php -S localhost:8080 router.php` and open http://localhost:8080 (MySQL must still be running). `router.php` blocks dotfiles such as `.env`, `uploads/` and `db/seed-data.json`, like `.htaccess` does under Apache. `python3 dev-server.py` also exists, but it only serves static files and cannot run the PHP API.

### Demo accounts

Every demo account uses the password `Practise2026!`.

| Account | Email |
|---|---|
| Student (with courses, lectures and quizzes) | `maya.chen@university.ca` |
| Admin (opens the admin console) | `owner@tutorai.app` |
| Other sample students | e.g. `jordan.okoro@student.example.edu` (two of them are deactivated, to test the block) |

### Cookies

| Cookie | Lifetime | Flags | What it holds |
|---|---|---|---|
| `TUTORAISESSID` | Session (deleted when the browser closes) | HttpOnly, SameSite=Lax (+ Secure on HTTPS) | The PHP session id. The user id is kept on the server in `$_SESSION`. A new id is issued at every sign-in to prevent session fixation. |
| `tutorai_remember` | 30 days, set only when **Remember me** is ticked | HttpOnly, SameSite=Lax (+ Secure on HTTPS) | `selector:validator`, two random values. The `remember_tokens` table stores the selector and only the SHA-256 hash of the validator, so a copy of the database can't be used to sign in. |

How "Remember me" behaves:

- **When the session has expired**, PHP checks the remember cookie, signs the user in again, and replaces the token with a new one (rotation).
- **If an old or forged validator is used**, every token for that user is deleted.
- **Tokens are removed** when you sign out (this browser's token and cookie), change or reset your password, are deactivated by an admin, or delete your account.

JavaScript can't read either cookie.

## Known limitations and future improvements

| Area | Current behaviour | Planned improvement |
|---|---|---|
| Password reset | No email server is configured, so the reset link is shown on screen in demo mode (disable with `DEMO_RESET_LINKS=false` in `.env`). | Send reset links by email (e.g. PHPMailer with SMTP). |
| Lecture files | PDFs only. Text is extracted in the browser with PDF.js, so scanned PDFs without a text layer can't be read by the AI. | Server-side extraction with OCR for scanned documents. |
| Upload size | Limited by PHP's `upload_max_filesize` and `post_max_size`; the admin setting allows up to 40 MB. | Chunked uploads for larger files. |
| AI features | Require an OpenAI API key (paid usage). Short-answer questions are graded by key-idea matching. The AI Tutor answers from the three best-matching lecture pages (keyword search, no embeddings) and does not use the student's quiz results. The reply is not streamed: it arrives whole and the page shows it word by word. A "quiz me on…" chat message is handled only by the demo (mock) tutor, not by `api/ai/chat.php`. | AI-assisted grading for short answers, vector search, real streaming. |
| Notifications | Created when events happen (lecture ready, quiz submitted, account status changes). | Scheduled study reminders. |
| Security | Sessions use HttpOnly, SameSite=Lax cookies and prepared statements throughout. | Add CSRF tokens and login rate limiting. |
| Testing | Tested in Chrome on XAMPP (PHP 8.2, MariaDB 10.4). | Cross-browser testing and deployment to a hosted server. |
