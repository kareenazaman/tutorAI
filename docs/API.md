# TutorAI API

The backend is plain PHP (PDO) and MySQL/MariaDB. There is no other server. The files are in `api/` and `api/ai/`. OpenAI is called from PHP with `curl` (`api/ai/lib.php`), so the key stays on the server.

Pages never call `fetch` themselves. They call `TutorAI.api.<service>.<method>()` in `assets/js/services/api.js`. That method sends a request to `api/<file>.php?action=<action>` with the session cookie (`credentials: 'include'`) and unwraps `data` from the reply.

`config.js` has a `realServices` flag per service. All of them are `true`, so every service uses PHP. The mock store in the browser (`mock-data.js`, `mock-ai.js`, `quiz-engine.js`) is a fallback and a cache, not the data source. The one place it still produces content is the demo generator, used when the server has no `OPENAI_API_KEY` (see "AI" below). The database tables are in [`db/tutorai_schema.sql`](../db/tutorai_schema.sql).

## Conventions

| | |
|---|---|
| URL | `api/<file>.php?action=<action>` plus a query string where shown (`id`, `courseId`, …). The AI files are `api/ai/chat.php`, `api/ai/quiz.php` and `api/ai/study.php`. |
| IDs | Prefixed strings: `usr_1001`, `crs_2001`, `lec_3001`, `qz_4001`, `q_…`, `att_…`, `conv_…`, `msg_…`, `ntf_…`. PHP maps them to integer keys (`parse_id()` / `pub_id()` in `helpers.php`). |
| Auth | PHP session cookie `TUTORAISESSID` (HttpOnly, SameSite=Lax). Optional "Remember me" cookie `tutorai_remember` (30 days). Every endpoint except `auth.php` and `app.php` answers **401** without a signed-in, active user. |
| Ownership | Student endpoints only return rows the signed-in student owns. Someone else's id gives **404**. |
| Roles | `users.role` is read from MySQL on every request. `admin.php` answers **403** to anyone but an admin. `assets/js/core/auth.js` repeats the check only to choose which page to show. |
| Request body | JSON (`Content-Type: application/json`), except the lecture upload, which is `multipart/form-data`. |
| Success | `{ "success": true, "data": … }` with status 200 (201 when something was created). |
| Errors | `{ "success": false, "message": "…", "errors": { "field": "…" } }`. Statuses used: 400, 401, 403, 404, 405 (wrong HTTP method), 409 (conflict), 410 (expired link), 413 (file too large), 422 (validation), 500 (unexpected error, details only in the PHP log), 503 (AI unavailable). |
| Field names | JSON uses camelCase (`lectureNumber`). HTML form `name`s are snake_case (`lecture_number`). Each page script maps one to the other. |
| Dates | ISO-8601 UTC strings. |
| Computed values | Course progress and mastery, quiz status and best score, topic averages and weekly goal progress are calculated on every request and never stored. |

`user` = `{ id, role, firstName, lastName, email, institution, program, yearOfStudy, bio, avatarUrl, avatarColor, title, status, statusChangedAt, createdAt, lastLoginAt }`. Password fields are never returned.

---

## `auth.php`

| `api.js` method | Request | Response |
|---|---|---|
| `auth.login({ email, password, remember })` | `POST ?action=login` | `user`. A new session id is issued. **401** with one generic message (it never says which field was wrong). **403** if the account is deactivated. |
| `auth.register({ firstName, lastName, email, password, acceptTerms })` | `POST ?action=register` | **201** `user`, already signed in. **403** when the admin setting `registration_open` is off. **409** email taken. **422** validation. |
| `auth.requestPasswordReset({ email })` | `POST ?action=forgot-password` | `{ ok, expiresInMinutes }`, plus `demoResetLink` when `DEMO_RESET_LINKS=true` (there is no email server). The reply is the same whether or not the account exists. |
| `auth.resetPassword({ token, password })` | `POST ?action=reset-password` | `{ ok: true }`. **410** invalid or expired token. |
| `auth.logout()` | `POST ?action=logout` | `{ ok: true }`. Ends the session and deletes this browser's remember token. |
| `auth.session()` | `GET ?action=session` | `{ user }`, or `{ user: null }` when signed out (never 401). |

## `users.php`, `settings.php`, `account.php`, `app.php`

| `api.js` method | Request | Response |
|---|---|---|
| `users.me()` | `GET users.php?action=me` | `user` |
| `users.updateProfile(changes)` | `PATCH users.php?action=me` (any of `firstName, lastName, email, institution, program, yearOfStudy, bio`) | `user`. **409** email taken. **422**. |
| `users.changePassword({ currentPassword, newPassword })` | `POST users.php?action=password` | `{ ok: true }`. **422** wrong current password. |
| `settings.get()` | `GET settings.php?action=get` | `{ notifications: { lectureReady, quizReady, weeklySummary, studyReminders }, weeklyGoalDays, reducedMotion, updatedAt }` (defaults until saved) |
| `settings.update(changes)` | `PATCH settings.php?action=update` (any subset; `weeklyGoalDays` 1–7, `reducedMotion` `'system'` or `'reduce'`) | settings. **422** out of range. |
| `account.export()` | `GET account.php?action=export` | One JSON document with everything stored about the student. Never includes the password hash. |
| `account.remove({ confirm, password })` | `POST account.php?action=delete` | `{ ok: true }`. Needs the current password and `confirm: "DELETE"`. Deletes the user and everything they own, deletes their uploaded PDFs, ends the session. Admin accounts can't delete themselves. |
| `app.settings()` | `GET app.php?action=settings` (no sign-in) | `{ maxUploadMb, allowedFileTypes, defaultQuizQuestions, aiEnabled, registrationOpen, maintenanceMessage }` (from `admin_settings`) |

## `courses.php` and `lectures.php`

| `api.js` method | Request | Response |
|---|---|---|
| `courses.list()` | `GET courses.php?action=list` | `course[]`, most recently opened first. Each course: `{ id, userId, code, title, instructor, term, color, description, status, createdAt, lastAccessedAt }` plus computed counts, `progress` and `mastery`. |
| `courses.get(id)` | `GET courses.php?action=get&id=` | `course`. **404**. |
| `courses.markAccessed(id)` | `POST courses.php?action=access&id=` | `course` |
| `courses.create(data)` | `POST courses.php?action=create` (`code, title, instructor, term, color, description`) | **201** `course`. **409** code already used by this student. **422**. |
| `courses.update(id, changes)` | `PATCH courses.php?action=update&id=` (any create field, plus `status`) | `course` |
| `courses.remove(id)` | `DELETE courses.php?action=delete&id=` | `{ ok, removed }`. Deletes the course's lectures, quizzes and conversations. |
| `lectures.list(courseId)` | `GET lectures.php?action=list&courseId=` | `lecture[]` `{ id, courseId, title, lectureNumber, topic, description, fileName, fileSizeKb, pageCount, status, failureReason, uploadedAt }` |
| `lectures.get(id)` | `GET lectures.php?action=get&id=` | `lecture` with its course, the saved summary and notes, and the quizzes that use it |
| `lectures.pages(id)` | `GET lectures.php?action=pages&id=` | `{ lectureId, pages: [{ page, heading, text }] }` |
| `lectures.markViewed(id)` | `POST lectures.php?action=view&id=` | `{ ok }` |
| `lectures.create(courseId, data)` | `POST lectures.php?action=upload&courseId=` (**multipart**: `lecture_file`, `title`, `lecture_number`, `description`) | **201** `lecture` with `status: 'uploading'`. The PDF is stored under `uploads/<user id>/`. **409** number already used, **413** too large, **422** not a PDF or invalid. |
| `lectures.savePages(id, pages)` | `POST lectures.php?action=save-pages&id=` (`{ pages: [{ page, heading, text }] }`) | `lecture`. The browser extracts the text with PDF.js and sends it here. |
| `lectures.updateStatus(id, status, reason)` | `PATCH lectures.php?action=status&id=` | `lecture`. The upload page moves it `uploading → extracting → processing → ready` or `failed`. Reaching `ready` creates a notification. |
| `lectures.remove(id)` | `DELETE lectures.php?action=delete&id=` | `{ ok }`. Also deletes the stored PDF. |

## `quizzes.php` and `attempts.php`

Questions are sent **without** the correct answer, explanation, model answer or keywords, except in a submitted attempt's results.

| `api.js` method | Request | Response |
|---|---|---|
| `quizzes.list({ courseId, status, source })` | `GET quizzes.php?action=list` | Saved quizzes (no drafts, no questions) with `status` (`not_started`, `in_progress`, `completed`), `attemptCount`, `bestScore`, `lastScore`, `inProgressAttemptId`, … |
| `quizzes.get(id)` | `GET quizzes.php?action=get&id=` | Quiz and questions without answers (drafts too, for the preview) |
| `quizzes.save(id, { title })` | `PATCH quizzes.php?action=save&id=` | A draft becomes a saved quiz |
| `quizzes.remove(id)` | `DELETE quizzes.php?action=delete&id=` | `{ ok }`. Also deletes its attempts. |
| (demo generator only) | `POST quizzes.php?action=create`, `PUT …?action=replace-questions&id=`, `PUT …?action=replace-question&id=&questionId=` | Used only when the server has no OpenAI key. The browser's demo generator writes the questions and PHP stores them. |
| `attempts.start(quizId, { fresh })` | `POST attempts.php?action=start&quizId=` | `{ attempt, quiz (no answers), resumed }`. Resumes the open attempt, else starts one. A preview is saved at this point. `attempt.deadlineAt` is set for timed quizzes. |
| `attempts.get(id)` | `GET attempts.php?action=get&id=` | In progress: `{ attempt, quiz (no answers), expired }`. Submitted: the quiz **with** answers and explanations, plus `byLecture`, `byTopic` and `previous`. |
| `attempts.save(id, patch)` | `PATCH attempts.php?action=save&id=` (`{ answers, currentIndex, flagged }`) | `{ ok }`. **409** if already submitted or past the time limit. |
| `attempts.submit(id)` | `POST attempts.php?action=submit&id=` | `{ id, score, total, percent }`. PHP grades from the stored answers (`grade_attempt()` in `api/quiz_lib.php`) and creates a notification. |
| `attempts.markViewed(id)` | `POST attempts.php?action=viewed&id=` | `{ firstView, resultsViewedAt }` |
| `attempts.listByQuiz(quizId)` | `GET attempts.php?action=by-quiz&quizId=` | Attempt summaries, newest first |
| `attempts.list({ status, courseId, limit })` | `GET attempts.php?action=list` | Attempt summaries |

Grading rules (in `api/quiz_lib.php`): `mcq` and `true_false` are exact. `multi` is all-or-nothing. `short` answers are matched against the question's keywords (with simple word stemming): 1 point if enough keywords match, 0.5 if about half, else 0. Short answers are **not** graded by an AI.

## `analytics.php`, `dashboard.php`, `activity.php`

All analytics calls accept `courseId`, `from` and `to` (ISO dates). They only count submitted attempts.

| `api.js` method | Request | Response |
|---|---|---|
| `analytics.summary(f)` | `GET analytics.php?action=summary` | `{ averageScore, quizzesCompleted, coursesStudied, topicsToRevise, inProgress }` |
| `analytics.performanceOverTime(f)` | `GET analytics.php?action=performance` | Per course: `{ courseId, code, title, color, points: [{ date, percent, attemptId, quizTitle }] }` |
| `analytics.byCourse(f)` | `GET analytics.php?action=courses` | `{ courseId, progress, mastery, attempts, … }` per course |
| `analytics.byTopic(f)` | `GET analytics.php?action=topics` | `{ topic, courseId, lectureId, average, best, attempts, scores, band }`, lowest first. `band` is `strong` (80 or more), `okay` (65–79) or `revise` (under 65). |
| `analytics.activity(f)` | `GET analytics.php?action=activity&tz=` | One entry per local day (`tz` is `getTimezoneOffset()`) |
| (used by `tutor.spaces()` and `tutor.context()`) | `GET analytics.php?action=learner[&courseId=]` | Progress, mastery and weak topics per course. Used for the AI Tutor's course cards and side panel. |
| `dashboard.summary()` | `GET dashboard.php?action=summary&weekStart=&tz=` | `{ user, weeklyGoal, stats, continueCourse, recentCourses, recentActivity, weakTopics, nextQuiz }` |
| `activity.list({ limit })` | `GET activity.php?action=list&limit=` | `[{ id, type, courseId, refId, title, createdAt, link }]` |

## `notifications.php`

| `api.js` method | Request | Response |
|---|---|---|
| `notifications.list()` | `GET notifications.php?action=list` | Latest 50, newest first: `{ id, type, title, message, link, isRead, createdAt }` |
| `notifications.markAllRead()` | `PATCH notifications.php?action=read-all` | `{ ok }` |
| `notifications.markRead(id)` | `PATCH notifications.php?action=mark-read&id=` | The notification |

They are created when a lecture becomes ready, when a quiz is submitted, and when an admin deactivates or reactivates an account.

## AI Tutor: `conversations.php` and `ai/chat.php`

Every conversation belongs to one user and **one course**. A lecture or conversation from another course is rejected (**422** or **409**).

| `api.js` method | Request | Response |
|---|---|---|
| `conversations.list({ courseId })` | `GET conversations.php?action=list[&courseId=]` | Conversations with course, lecture title, message count and preview |
| `conversations.get(id)` | `GET conversations.php?action=get&id=` | conversation |
| `conversations.create({ courseId, lectureId, title })` | `POST conversations.php?action=create` | **201** conversation |
| `conversations.rename(id, title)` | `PATCH conversations.php?action=rename&id=` | conversation |
| `conversations.remove(id)` | `DELETE conversations.php?action=delete&id=` | `{ ok }` (messages are deleted too) |
| `account.deleteAllChats()` | `DELETE conversations.php?action=delete-all` | `{ deleted }` |
| `messages.list(conversationId)` | `GET conversations.php?action=messages&id=` | `[{ id, role, content, sources, context, status, stopped, createdAt }]`, oldest first |
| `messages.update(id, { content, stopped })` | `PATCH conversations.php?action=stop-message&id=msg_…` | The message. Keeps the part of an answer the student saw before pressing Stop. |
| `ai.chat({ conversationId, courseId, lectureId, message, replaceMessageId })` | `POST ai/chat.php` | `{ conversation, userMessage, message: { id, content, sources: [{ lectureId, page, snippet }], context } }` |

How `ai/chat.php` answers:

1. It checks the session and the admin setting `ai_enabled` (otherwise **503** with `code: "AI_DISABLED"`).
2. It checks the course (and optional lecture) belongs to the user, creates the conversation on the first message, and saves the question. The question is limited to 2,000 characters (**422**).
3. It finds the 3 best-matching pages of that course's ready lectures with a MySQL FULLTEXT search (the first 3 pages if nothing matches). If the course has no ready lectures it replies without calling OpenAI.
4. It sends a system prompt ("answer ONLY from the numbered sources, cite them as [1], [2]"), those pages, the last 6 stored messages and the question to OpenAI Chat Completions (`OPENAI_MODEL`, default `gpt-4o-mini`, temperature 0.2, 700 tokens, 30 s timeout).
5. It keeps only citations that match a page it sent, turns them into links to `lecture.html?id=…&page=…`, and saves the reply with its `sources`.
6. On any OpenAI failure (or no key) the reply is stored with status `error` and PHP answers **503**: `{ success: false, message, conversation, userMessage, failedMessage }`. `api.js` reshapes it so the page shows a Retry button. The key and raw errors are never sent to the browser.

`replaceMessageId` regenerates an earlier reply. The reply arrives in one piece. The page then shows it word by word, which is a display effect, not streaming. The chat uses lecture text only: it does not use the student's quiz results, and it does not turn "quiz me on…" into a quiz.

## AI quizzes, summaries and study notes: `ai/quiz.php` and `ai/study.php`

| `api.js` method | Request | Response |
|---|---|---|
| `quizzes.generate(opts)` | `POST ai/quiz.php?action=generate` (`{ courseId, lectureIds[], count (5, 10, 15, 20), difficulty (easy, medium, hard, mixed), types[] (mcq, multi, true_false, short), explanations, timeLimitMin, source (ai, lecture, weak-topics, retry), focusTerms[], topics[], fromAttemptId, title }`) | **201** A **draft** quiz without answers, plus `notice` if fewer questions could be written. **422** no ready lectures or invalid settings. |
| `quizzes.regenerate(id)` | `POST ai/quiz.php?action=regenerate&id=` | The draft with new questions (drafts only, **409** otherwise) |
| `quizzes.swapQuestion(id, questionId)` | `POST ai/quiz.php?action=swap&id=&questionId=` | The replacement question (no answer) |
| `ai.summarize({ lectureId })` | `POST ai/study.php?action=summary&lectureId=` | The saved summary `{ content (Markdown), sources, model, createdAt }`. Replaces the previous one. |
| `ai.studyNotes({ lectureId })` | `POST ai/study.php?action=notes&lectureId=` | Same shape. Logs `notes_generated`. |
| (demo fallback) | `POST ai/study.php?action=save-demo&lectureId=` (`{ kind, content, sources }`) | Stores text the browser's demo generator wrote. Refused (**409**) when the server has an OpenAI key. |

- **Quizzes:** PHP picks up to 10 pages from the chosen lectures (pages behind earlier mistakes first, then pages matching `focusTerms`, then pages spread across the lectures). It asks OpenAI for JSON (temperature 0.4, 60 s timeout). Each question must cite a page that was sent, and PHP sets its lecture, page and topic. Invalid replies are retried once. The result is saved as a draft until `quizzes.save`.
- **Summaries and notes:** only that lecture's pages are sent (up to 24,000 characters). Citations to pages that do not exist are removed.
- **No key:** `quiz.php` and `study.php` answer **503** with `code: "AI_NOT_CONFIGURED"`. `api.js` then uses the demo generator in the browser (`mock-ai.js`) and stores the result through `quizzes.php` or `ai/study.php?action=save-demo`. These results are labelled "Demo response". Any other AI failure is a friendly **503** that the page shows with a "Try again" action.
- **Admin switch:** `ai_enabled = 0` makes the chat and quiz endpoints answer **503** `AI_DISABLED` and gives no demo fallback.
- `quizzes.parse({ text })` (the "Describe the quiz you want" box) has no PHP endpoint. A rule-based parser in the browser reads the text (`mock-ai.js`).

## `admin.php` (admin only, **403** otherwise)

Admins see account details and **counts**. They never see chat messages, notes, lecture text, quiz questions or answers.

| `api.js` method | Request | Response |
|---|---|---|
| `admin.summary()` | `GET admin.php?action=summary` | Counts of students, new students, deactivated accounts, active users, courses and lectures (by status) |
| `admin.users({ q, status })` | `GET admin.php?action=users&q=&status=` | Student rows with usage counts and the last status change (students only, newest first) |
| `admin.setUserStatus(id, { status, reason })` | `PATCH admin.php?action=user-status&id=` | The updated row. `reason` is required (5–300 characters). Deactivating deletes that student's remember tokens, and their open session ends on their next request. **404** not a student, **409** already in that state, **422**. |
| `admin.lectures()` | `GET admin.php?action=lectures` | `{ counts, items }`: lectures that are not ready, newest first (at most 20) |
| `admin.activity({ limit })` | `GET admin.php?action=activity&limit=` | Generic activity labels (no titles, message text or scores). `limit` is at most 50. |
| (Admin settings section) | `GET admin.php?action=settings`, `PATCH admin.php?action=settings-update` (`{ key: value, … }`) | The `admin_settings` rows. Each value is validated per key. Keys: `max_upload_mb`, `allowed_file_types`, `default_quiz_questions`, `ai_enabled`, `registration_open`, `maintenance_message`. |

## Browser-only: `api.dev`

`api.dev.resetMockData()` and `api.dev.inspect()` work on the mock store in `localStorage` only. They have no PHP endpoint and are for development.
