-- Admin settings: platform options the admin console edits (api/admin.php, role admin)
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
  ('max_upload_mb',          '20',  'Largest lecture PDF a student can upload, in MB (1–40).',                     (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1)),
  ('allowed_file_types',     'pdf', 'File types accepted for lecture uploads (comma-separated; PDF is the only type TutorAI can read).', (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1)),
  ('default_quiz_questions', '10',  'Questions preselected when a student creates a quiz (5, 10, 15 or 20).',     (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1)),
  ('ai_enabled',             '1',   'AI features on (1) or off (0): AI Tutor chat, quiz writing, summaries, notes.', (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1)),
  ('registration_open',      '1',   'New students can create accounts (1) or registration is closed (0).',       (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1)),
  ('maintenance_message',    '',    'Shown as a banner to everyone when not empty.',                             (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id LIMIT 1));
