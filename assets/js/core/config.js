/**
 * TutorAI — global namespace & app configuration
 * ------------------------------------------------------------------
 * Every module attaches itself to window.TutorAI so the app runs from
 * plain <script> tags (no bundler, works when opened from disk or
 * served by Apache/PHP later).
 *
 *   TutorAI.config      app settings (this file)
 *   TutorAI.utils       DOM + formatting helpers
 *   TutorAI.navigation  sidebar menus for each shell
 *   TutorAI.mockData    seed data for the mock store (mock mode only)
 *   TutorAI.api         service layer — the ONLY thing pages talk to
 *   TutorAI.ui          toasts, empty states, loaders, modals
 *   TutorAI.components  sidebar / topbar / notification renderers
 *   TutorAI.shell       boots the application layout
 */
window.TutorAI = window.TutorAI || {};

TutorAI.config = Object.freeze({
  appName: 'TutorAI',
  tagline: 'Learn. Practise. Improve.',
  version: '1.7.1',

  /**
   * Data source switch.
   *   true  → api.js resolves every call from mock-data.js
   *   false → api.js calls the real backends below
   */
  useMockData: true,
  mockLatencyMs: 350,

  /**
   * Mock AI (services/mock-ai.js) — mock mode only.
   *   mockAiLatencyMs  delay before an AI reply starts "streaming"
   *   mockAiFailRate   0–1 chance that any AI call fails, to test error states
   *                    (a chat message containing "/error" always fails once)
   */
  mockAiLatencyMs: 900,
  mockAiFailRate: 0,

  /**
   * Per-service backend switch (while useMockData is true).
   *   true  → the service calls the real PHP + MySQL API (api/*.php)
   *   false → the service stays on the mock store
   * A real service's results are mirrored into the mock store so the
   * services that are still mock (quizzes, AI…) keep seeing the same
   * user, courses and lectures.
   */
  realServices: Object.freeze({
    auth: true,       // api/auth.php   — sign in/out, register, password reset
    users: true,      // api/users.php  — profile, change password
    admin: true,      // api/admin.php  — admin console (role checked in PHP)
    courses: true,    // api/courses.php — course CRUD (owner only)
    lectures: true,   // api/lectures.php — PDF upload, page text (PDF.js), list/get/delete
    tutor: true,      // api/conversations.php + api/ai/chat.php — chats in MySQL, replies from OpenAI
                      // (summaries, study notes and quiz generation stay on the mock AI)
    quizzes: true,    // api/quizzes.php — quizzes in MySQL; a generated quiz is a server-side preview until saved
    attempts: true,   // api/attempts.php — start / autosave / submit, graded in PHP (needs quizzes)
    analytics: true,  // api/analytics.php, activity.php, dashboard.php — progress, mastery, charts, dashboard,
                      // and the AI Tutor's learner context, all from attempts in MySQL (needs quizzes + attempts)
    ai: true,         // api/ai/quiz.php + api/ai/study.php — quiz questions, summaries and study notes written
                      // by OpenAI in PHP and saved in MySQL. With no OPENAI_API_KEY on the server, the demo
                      // generator in the browser is used instead (its results are saved to MySQL too)
    settings: true,   // api/settings.php — notifications, weekly goal and reduced motion in user_settings
    account: true,    // api/account.php — Download my data (JSON export) and Delete account (password + DELETE)
    notifications: true   // api/notifications.php — the bell: lecture ready, quiz submitted, account (de)activated
  }),

  /** PHP + MySQL endpoints, relative to the project root (api/auth.php …) */
  apiBaseUrl: 'api',

  /** Python FastAPI service for AI features (tutor chat, quiz generation) */
  aiBaseUrl: 'http://localhost:8000',

  /**
   * Browser storage keys — prefixed to avoid collisions.
   * Never store passwords or tokens in browser storage.
   */
  storageKeys: Object.freeze({
    sidebarCollapsed: 'tai.sidebar.collapsed',   // localStorage
    rememberedEmail:  'tai.auth.email',           // localStorage, "Remember me" on login
    motion:           'tai.pref.motion',          // localStorage, per-device copy of Settings → reduced motion ('system' | 'reduce')
    mockDb:           'tai.mockdb.v1'             // localStorage, mock store (api.js) — never holds passwords
  }),

  /** Breakpoints mirrored from layout.css */
  breakpoints: Object.freeze({
    drawer: 991.98,   // below this the sidebar becomes an off-canvas drawer
    rail: 1199.98     // below this the sidebar defaults to the icon rail
  })
});
