-- ============================================================================
-- TutorAI — MySQL / MariaDB schema (merged)
-- Combines the two team files (ai_assistant.sql + ai_database.sql) into one
-- script that runs top to bottom, with foreign keys between all tables.
--
-- Run:  mysql -u root -p < tutorai_schema.sql      (or Import in phpMyAdmin)
-- Safe to re-run: it drops and recreates the TutorAI tables.
-- Tested on MariaDB 10.11 (XAMPP ships MariaDB 10.4+; MySQL 8 also works).
-- ============================================================================

CREATE DATABASE IF NOT EXISTS tutorai
  CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE tutorai;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS remember_tokens, admin_settings, attempt_answers, attempts, questions, quiz_lectures, quizzes,
  messages, conversations, lecture_notes, lecture_summaries, lecture_pages,
  lectures, courses, notifications, activity_log, admin_actions,
  user_settings, password_resets, users;
SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- USERS & ACCOUNT
-- ----------------------------------------------------------------------------
CREATE TABLE users (
  user_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  role              ENUM('student','admin') NOT NULL DEFAULT 'student',
  first_name        VARCHAR(60)  NOT NULL,
  last_name         VARCHAR(60)  NOT NULL DEFAULT '',
  email             VARCHAR(254) NOT NULL,
  password_hash     VARCHAR(255) NOT NULL,              -- PHP password_hash()
  institution       VARCHAR(120) NOT NULL DEFAULT '',
  program           VARCHAR(120) NOT NULL DEFAULT '',
  year_of_study     TINYINT UNSIGNED NULL,
  bio               VARCHAR(280) NOT NULL DEFAULT '',
  avatar_url        VARCHAR(500) NULL,
  title             VARCHAR(80)  NULL,                  -- e.g. "Platform Owner" for admins
  avatar_color      ENUM('lavender','powder','sage','butter','pink','peach') NOT NULL DEFAULT 'lavender',
  status            ENUM('active','deactivated') NOT NULL DEFAULT 'active',
  status_changed_at DATETIME(3) NULL,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  last_login_at     DATETIME(3) NULL,
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (user_id),
  KEY idx_users_created_by (created_by),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role_status (role, status, created_at),
  CONSTRAINT fk_users_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=1001;

CREATE TABLE password_resets (
  reset_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  reset_token_hash  CHAR(64) NOT NULL,                  -- hash('sha256', $token); never store the raw token
  expires_at        DATETIME(3) NOT NULL,
  used_at           DATETIME(3) NULL,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (reset_id),
  KEY idx_password_resets_created_by (created_by),
  UNIQUE KEY uq_password_resets_token (reset_token_hash),
  KEY idx_password_resets_user (user_id, expires_at),
  CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_password_resets_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE user_settings (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  setting_name      VARCHAR(100) NOT NULL,              -- e.g. 'weekly_goal_hours', 'reduced_motion'
  setting_value     TEXT NULL,
  updated_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_settings_pair (user_id, setting_name),
  KEY idx_user_settings_created_by (created_by),
  CONSTRAINT fk_user_settings_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_user_settings_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE admin_actions (
  action_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id          INT UNSIGNED NULL,
  user_id           INT UNSIGNED NOT NULL,
  action            ENUM('activate','deactivate') NOT NULL,
  from_status       ENUM('active','deactivated') NOT NULL,
  to_status         ENUM('active','deactivated') NOT NULL,
  reason            VARCHAR(300) NOT NULL,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (action_id),
  KEY idx_admin_actions_created_by (created_by),
  KEY idx_admin_actions_user (user_id, created_at),
  KEY idx_admin_actions_admin (admin_id, created_at),
  CONSTRAINT fk_admin_actions_admin FOREIGN KEY (admin_id) REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT fk_admin_actions_user  FOREIGN KEY (user_id)  REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_admin_actions_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE notifications (
  notification_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  type              ENUM('lecture','quiz','progress','reminder','system') NOT NULL,
  title             VARCHAR(120) NOT NULL,
  message           VARCHAR(300) NOT NULL,
  link              VARCHAR(300) NULL,
  is_read           TINYINT(1) NOT NULL DEFAULT 0,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (notification_id),
  KEY idx_notifications_created_by (created_by),
  KEY idx_notifications_user_read (user_id, is_read, created_at),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=5001;

-- ----------------------------------------------------------------------------
-- COURSES & LECTURES
-- ----------------------------------------------------------------------------
CREATE TABLE courses (
  course_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,              -- owner (each student has their own courses)
  code              VARCHAR(20)  NOT NULL,
  title             VARCHAR(120) NOT NULL,
  instructor        VARCHAR(120) NOT NULL DEFAULT '',
  term              VARCHAR(40)  NOT NULL DEFAULT '',
  color             ENUM('lavender','powder','sage','butter','pink','peach') NOT NULL DEFAULT 'lavender',
  description       VARCHAR(500) NOT NULL DEFAULT '',
  status            ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  last_accessed_at  DATETIME(3) NULL,
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (course_id),
  KEY idx_courses_created_by (created_by),
  UNIQUE KEY uq_courses_user_code (user_id, code),
  KEY idx_courses_user_accessed (user_id, last_accessed_at),
  CONSTRAINT fk_courses_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_courses_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=2001;

CREATE TABLE lectures (
  lecture_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id         INT UNSIGNED NOT NULL,
  title             VARCHAR(150) NOT NULL,
  lecture_number    SMALLINT UNSIGNED NULL,
  topic             VARCHAR(120) NOT NULL DEFAULT '',
  description       VARCHAR(500) NOT NULL DEFAULT '',
  file_name         VARCHAR(255) NOT NULL,
  file_size_kb      INT UNSIGNED NOT NULL,
  storage_path      VARCHAR(500) NOT NULL,              -- path under uploads/, never a public URL
  page_count        SMALLINT UNSIGNED NULL,
  status            ENUM('uploading','extracting','processing','ready','failed') NOT NULL DEFAULT 'uploading',
  failure_reason    VARCHAR(255) NULL,
  uploaded_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (lecture_id),
  KEY idx_lectures_created_by (created_by),
  KEY idx_lectures_course_status (course_id, status),
  KEY idx_lectures_course_number (course_id, lecture_number),
  CONSTRAINT fk_lectures_course FOREIGN KEY (course_id) REFERENCES courses (course_id) ON DELETE CASCADE,
  CONSTRAINT fk_lectures_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=3001;

CREATE TABLE lecture_pages (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lecture_id        INT UNSIGNED NOT NULL,
  page_number       SMALLINT UNSIGNED NOT NULL,
  heading           VARCHAR(200) NOT NULL DEFAULT '',
  body              MEDIUMTEXT NOT NULL,                -- extracted text; what the AI searches and cites
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (id),
  UNIQUE KEY uq_lecture_pages_pair (lecture_id, page_number),
  KEY idx_lecture_pages_created_by (created_by),
  FULLTEXT KEY ft_lecture_pages (heading, body),
  CONSTRAINT fk_lecture_pages_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE CASCADE,
  CONSTRAINT fk_lecture_pages_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE lecture_summaries (
  summary_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lecture_id        INT UNSIGNED NOT NULL,
  content           MEDIUMTEXT NOT NULL,                -- Markdown
  sources           JSON NOT NULL,                      -- [{lectureId, page, snippet}]
  model             VARCHAR(60) NULL,                   -- OpenAI model, or 'demo' for the built-in generator
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (summary_id),
  KEY idx_lecture_summaries_created_by (created_by),
  UNIQUE KEY uq_lecture_summaries_lecture (lecture_id),
  CONSTRAINT fk_lecture_summaries_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE CASCADE,
  CONSTRAINT fk_lecture_summaries_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE lecture_notes (
  notes_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lecture_id        INT UNSIGNED NOT NULL,
  content           MEDIUMTEXT NOT NULL,
  sources           JSON NOT NULL,
  model             VARCHAR(60) NULL,                   -- OpenAI model, or 'demo' for the built-in generator
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (notes_id),
  KEY idx_lecture_notes_created_by (created_by),
  UNIQUE KEY uq_lecture_notes_lecture (lecture_id),
  CONSTRAINT fk_lecture_notes_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE CASCADE,
  CONSTRAINT fk_lecture_notes_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- AI TUTOR
-- A conversation belongs to exactly ONE course and never changes course
-- (this is what enforces course isolation for the AI).
-- ----------------------------------------------------------------------------
CREATE TABLE conversations (
  conversation_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  course_id         INT UNSIGNED NOT NULL,
  lecture_id        INT UNSIGNED NULL,                  -- optional: chat scoped to one lecture
  title             VARCHAR(255) NOT NULL DEFAULT 'New conversation',
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (conversation_id),
  KEY idx_conversations_created_by (created_by),
  KEY idx_conversations_user_course (user_id, course_id, updated_at),
  CONSTRAINT fk_conversations_user    FOREIGN KEY (user_id)    REFERENCES users (user_id)       ON DELETE CASCADE,
  CONSTRAINT fk_conversations_course  FOREIGN KEY (course_id)  REFERENCES courses (course_id)   ON DELETE CASCADE,
  CONSTRAINT fk_conversations_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE SET NULL,
  CONSTRAINT fk_conversations_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=6001;

CREATE TABLE messages (
  message_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id   INT UNSIGNED NOT NULL,
  sender_type       ENUM('user','assistant') NOT NULL,
  message_content   MEDIUMTEXT NOT NULL,                -- Markdown (rendered + sanitized in the browser)
  sources           JSON NULL,                          -- [{lectureId, page, snippet}] for assistant replies
  context           JSON NULL,                          -- learner data used, e.g. [{type, label, link}]
  status            ENUM('complete','stopped','error') NOT NULL DEFAULT 'complete',
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (message_id),
  KEY idx_messages_created_by (created_by),
  KEY idx_messages_conversation (conversation_id, created_at),
  CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations (conversation_id) ON DELETE CASCADE,
  CONSTRAINT fk_messages_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- QUIZZES
-- Each question carries its own lecture_id, so a quiz spanning several
-- lectures credits each lecture separately (progress & mastery).
-- ----------------------------------------------------------------------------
CREATE TABLE quizzes (
  quiz_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  course_id         INT UNSIGNED NOT NULL,              -- one course per quiz (same isolation rule)
  quiz_title        VARCHAR(255) NOT NULL,
  description       TEXT NULL,
  source            ENUM('ai','lecture','weak-topics','retry') NOT NULL DEFAULT 'ai',
  difficulty        ENUM('easy','medium','hard','mixed') NOT NULL DEFAULT 'medium',
  include_explanations TINYINT(1) NOT NULL DEFAULT 1,
  time_limit_min    SMALLINT UNSIGNED NULL,
  status            ENUM('draft','ready') NOT NULL DEFAULT 'ready', -- draft = generated, shown as a preview, not saved yet
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (quiz_id),
  KEY idx_quizzes_created_by (created_by),
  KEY idx_quizzes_user_course (user_id, course_id, created_at),
  CONSTRAINT fk_quizzes_user   FOREIGN KEY (user_id)   REFERENCES users (user_id)     ON DELETE CASCADE,
  CONSTRAINT fk_quizzes_course FOREIGN KEY (course_id) REFERENCES courses (course_id) ON DELETE CASCADE,
  CONSTRAINT fk_quizzes_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=4001;

CREATE TABLE quiz_lectures (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  quiz_id           INT UNSIGNED NOT NULL,
  lecture_id        INT UNSIGNED NOT NULL,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (id),
  UNIQUE KEY uq_quiz_lectures_pair (quiz_id, lecture_id),
  KEY idx_quiz_lectures_created_by (created_by),
  KEY idx_quiz_lectures_lecture (lecture_id),
  CONSTRAINT fk_quiz_lectures_quiz    FOREIGN KEY (quiz_id)    REFERENCES quizzes (quiz_id)     ON DELETE CASCADE,
  CONSTRAINT fk_quiz_lectures_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE CASCADE,
  CONSTRAINT fk_quiz_lectures_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE questions (
  question_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  quiz_id           INT UNSIGNED NOT NULL,
  position          SMALLINT UNSIGNED NOT NULL,         -- order within the quiz (1, 2, 3…)
  question_type     ENUM('mcq','multi','true_false','short') NOT NULL,
  question_text     TEXT NOT NULL,                      -- Markdown
  options_json      JSON NULL,                          -- [{id, text}] for mcq / multi / true_false
  correct_answer    JSON NOT NULL,                      -- option ids, or {modelAnswer, keywords[]} for short
  explanation       TEXT NULL,
  lecture_id        INT UNSIGNED NULL,                  -- source lecture (credits progress)
  page_number       SMALLINT UNSIGNED NULL,             -- source page (for "see page 4" links)
  topic             VARCHAR(120) NOT NULL DEFAULT '',   -- for weak-topic analytics
  difficulty        ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  points            DECIMAL(6,2) NOT NULL DEFAULT 1.00,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (question_id),
  KEY idx_questions_created_by (created_by),
  UNIQUE KEY uq_questions_quiz_position (quiz_id, position),
  KEY idx_questions_lecture_topic (lecture_id, topic),
  CONSTRAINT fk_questions_quiz    FOREIGN KEY (quiz_id)    REFERENCES quizzes (quiz_id)     ON DELETE CASCADE,
  CONSTRAINT fk_questions_lecture FOREIGN KEY (lecture_id) REFERENCES lectures (lecture_id) ON DELETE SET NULL,
  CONSTRAINT fk_questions_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE attempts (
  attempt_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  quiz_id           INT UNSIGNED NOT NULL,
  user_id           INT UNSIGNED NOT NULL,
  status            ENUM('in_progress','submitted') NOT NULL DEFAULT 'in_progress',
  current_index     SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- for Resume
  flagged           JSON NULL,                          -- [questionId, …]
  question_order    JSON NULL,                          -- [questionId, …] (retries are shuffled)
  shuffle_options   TINYINT(1) NOT NULL DEFAULT 0,      -- retries also shuffle each question's options
  score             DECIMAL(8,2) NULL,                  -- set by PHP on submit (server-side grading)
  total             DECIMAL(8,2) NULL,
  percent           DECIMAL(5,2) NULL,
  timed_out         TINYINT(1) NOT NULL DEFAULT 0,
  started_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  submitted_at      DATETIME(3) NULL,
  results_viewed_at DATETIME(3) NULL,                   -- first time the results page was opened
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (attempt_id),
  KEY idx_attempts_created_by (created_by),
  KEY idx_attempts_user_submitted (user_id, status, submitted_at),
  KEY idx_attempts_quiz (quiz_id),
  CONSTRAINT fk_attempts_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes (quiz_id) ON DELETE CASCADE,
  CONSTRAINT fk_attempts_user FOREIGN KEY (user_id) REFERENCES users (user_id)   ON DELETE CASCADE,
  CONSTRAINT fk_attempts_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE attempt_answers (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  attempt_id        INT UNSIGNED NOT NULL,
  question_id       INT UNSIGNED NOT NULL,
  selected_answer   JSON NULL,                          -- option id(s) or {text} for short answers
  is_correct        TINYINT(1) NULL,                    -- NULL until graded
  points_awarded    DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  feedback          TEXT NULL,                          -- short-answer feedback
  answered_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (id),
  UNIQUE KEY uq_attempt_answers_pair (attempt_id, question_id),
  KEY idx_attempt_answers_created_by (created_by),
  KEY idx_attempt_answers_question (question_id),
  CONSTRAINT fk_attempt_answers_attempt  FOREIGN KEY (attempt_id)  REFERENCES attempts (attempt_id)   ON DELETE CASCADE,
  CONSTRAINT fk_attempt_answers_question FOREIGN KEY (question_id) REFERENCES questions (question_id) ON DELETE CASCADE,
  CONSTRAINT fk_attempt_answers_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- ACTIVITY LOG (dashboard "recent activity", study heatmap)
-- ----------------------------------------------------------------------------
CREATE TABLE activity_log (
  activity_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  type              ENUM('course_created','course_updated','course_deleted','lecture_uploaded',
                         'lecture_failed','lecture_deleted','lecture_viewed','chat_message',
                         'notes_generated','quiz_created','quiz_submitted') NOT NULL,
  course_id         INT UNSIGNED NULL,
  ref_id            VARCHAR(20) NULL,                   -- e.g. 'qz_4002', 'lec_3005'
  title             VARCHAR(200) NOT NULL,
  created_at        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- user who created the row (NULL if that user was deleted)
  PRIMARY KEY (activity_id),
  KEY idx_activity_log_created_by (created_by),
  KEY idx_activity_user_created (user_id, created_at),
  KEY idx_activity_user_type (user_id, type, created_at),
  CONSTRAINT fk_activity_user   FOREIGN KEY (user_id)   REFERENCES users (user_id)     ON DELETE CASCADE,
  CONSTRAINT fk_activity_course FOREIGN KEY (course_id) REFERENCES courses (course_id) ON DELETE SET NULL,
  CONSTRAINT fk_activity_log_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=7001;

-- ----------------------------------------------------------------------------
-- ADMIN SETTINGS (admin console → Admin settings; read by the app)
-- created_by is filled in by db/seed.php once the admin account exists.
-- ----------------------------------------------------------------------------
CREATE TABLE admin_settings (
  setting_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  setting_key       VARCHAR(60)  NOT NULL,
  setting_value     TEXT         NOT NULL,
  description       VARCHAR(255) NOT NULL DEFAULT '',
  created_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- admin who created the setting (NULL if that user was deleted)
  PRIMARY KEY (setting_id),
  UNIQUE KEY uq_admin_settings_key (setting_key),
  KEY idx_admin_settings_created_by (created_by),
  CONSTRAINT fk_admin_settings_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO admin_settings (setting_key, setting_value, description, created_by) VALUES
  ('max_upload_mb',          '20',  'Largest lecture PDF a student can upload, in MB (1–40).',                     NULL),
  ('allowed_file_types',     'pdf', 'File types accepted for lecture uploads (comma-separated; PDF is the only type TutorAI can read).', NULL),
  ('default_quiz_questions', '10',  'Questions preselected when a student creates a quiz (5, 10, 15 or 20).',     NULL),
  ('ai_enabled',             '1',   'AI features on (1) or off (0): AI Tutor chat, quiz writing, summaries, notes.', NULL),
  ('registration_open',      '1',   'New students can create accounts (1) or registration is closed (0).',       NULL),
  ('maintenance_message',    '',    'Shown as a banner to everyone when not empty.',                             NULL);

-- ----------------------------------------------------------------------------
-- REMEMBER-ME TOKENS (login "Remember me" cookie, 30 days)
-- ----------------------------------------------------------------------------
CREATE TABLE remember_tokens (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,
  selector          CHAR(24)     NOT NULL,              -- public half of the cookie, finds the row
  token_hash        CHAR(64)     NOT NULL,              -- hash('sha256', validator); the validator is never stored
  expires_at        DATETIME(3)  NOT NULL,              -- 30 days after sign-in (or the last automatic sign-in)
  last_used_at      DATETIME(3)  NULL,
  created_at        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_by        INT UNSIGNED NULL,                  -- the user who signed in with "Remember me"
  PRIMARY KEY (id),
  UNIQUE KEY uq_remember_tokens_selector (selector),
  KEY idx_remember_tokens_user (user_id, expires_at),
  KEY idx_remember_tokens_created_by (created_by),
  CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_remember_tokens_created_by FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB;
