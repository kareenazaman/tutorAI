/**
 * Regenerates db/seed-data.json from the frontend's mock data, so MySQL starts
 * with exactly what the mock store shows:
 *   node db/tools/export-seed.js
 * Users, courses, lectures, activity and lecture text come from
 * assets/js/data/*.js; the demo student's quizzes and attempts are built by
 * running the mock store itself (api.js + mock-ai.js) in a sandbox.
 */
const fs = require('fs'), vm = require('vm'), path = require('path');
const root = path.resolve(__dirname, '../..');
const read = (f) => fs.readFileSync(path.join(root, 'assets/js', f), 'utf8');

const store = {};
const document = { documentElement: { dataset: {}, classList: { add() {}, remove() {}, toggle() {} } }, body: { dataset: {} }, addEventListener() {}, querySelector() { return null; } };
const window = {
  TutorAI: {}, document, location: { href: 'http://localhost/' }, matchMedia: () => ({ matches: false, addEventListener() {} }),
  localStorage: { getItem: k => store[k] ?? null, setItem: (k, v) => { store[k] = String(v); }, removeItem: k => { delete store[k]; } },
  addEventListener() {}, dispatchEvent() {}
};
const ctx = vm.createContext({ window, document, matchMedia: window.matchMedia, TutorAI: window.TutorAI, console, CustomEvent: function () {}, URL, URLSearchParams, setTimeout, clearTimeout });
['core/config.js', 'core/utils.js', 'data/mock-data.js', 'data/lecture-content.js', 'services/mock-ai.js', 'services/quiz-engine.js', 'services/api.js']
  .forEach(f => vm.runInContext(read(f), ctx, { filename: f }));

const T = window.TutorAI, m = T.mockData, db = T.api.dev.inspect();
const quizzes = db.quizzes.filter(q => q.status === 'ready');
const out = {
  users: m.users, courses: m.courses, lectures: m.lectures, lectureTopics: m.lectureTopics,
  // the store's activity: the seed rows plus the generated month of study (quiz_submitted, lecture_viewed, chat_message…)
  activity: db.activity.filter(a => m.users.some(u => u.id === a.userId)),
  lecturePages: Object.fromEntries(Object.entries(T.mockLectureContent).map(([k, v]) => [k, v.map(p => ({ heading: p.heading, body: p.text }))])),
  quizzes,
  attempts: db.attempts.filter(a => quizzes.some(q => q.id === a.quizId))
};
fs.writeFileSync(path.join(root, 'db/seed-data.json'), JSON.stringify(out, null, 1));
console.log(`${out.users.length} users, ${out.courses.length} courses, ${out.lectures.length} lectures, ${out.quizzes.length} quizzes, ${out.attempts.length} attempts`);
