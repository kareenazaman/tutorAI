/**
 * TutorAI — course UI pieces shared by the dashboard, My Courses,
 * the course workspace and the upload page.
 *
 *   TutorAI.components.CourseCard.render(course, { menu: true })
 *   TutorAI.components.CourseUI.lectureStatus(status)   → badge HTML
 *   TutorAI.components.CourseUI.scoreBadge(score)       → badge HTML
 *   TutorAI.components.CourseUI.courseUrl(id, tab)      → URL string
 */
(function (T) {
  'use strict';

  const { escape, url, timeAgo, formatFileSize } = T.utils;
  T.components = T.components || {};

  const COLORS = ['lavender', 'powder', 'sage', 'butter', 'pink', 'peach'];
  const COLOR_LABELS = { lavender: 'Lavender', powder: 'Powder blue', sage: 'Mint', butter: 'Butter', pink: 'Pink', peach: 'Peach' };

  /**
   * The one course icon used everywhere a course is shown (cards, course header, AI Tutor
   * cards, dashboard, search). Picked from keywords in the title and code, first match wins;
   * then from the subject prefix of the code (COMP 3610 → COMP); else a book.
   * Every name exists in the pinned Lucide build (lucide@1.73.0).
   */
  const COURSE_ICON_RULES = [
    [/\bpsycholog|\bpsych\b|\bpsyc\b/, 'brain-circuit'],                                   // psychology
    [/database|\bsql\b|data model/, 'database'],                                             // database / SQL
    [/machine learning|deep learning|artificial intelligence|\bai\b|neural/, 'brain'],       // machine learning / AI
    [/\bweb\b|programming|software|coding|\bcode\b|computer science|algorithm|data structure/, 'code'],   // web / programming
    [/math|statistic|probab|calculus|algebra|geometry|discrete/, 'sigma'],                   // math / statistics
    [/chemi/, 'flask-conical'],                                                               // chemistry
    [/biolog|genetic|\bcell\b|anatomy/, 'dna'],                                              // biology
    [/physic/, 'atom'],                                                                       // physics
    [/business|econom|finance|accounting|marketing|management|enterprise/, 'briefcase'],      // business / economics
    [/histor/, 'landmark'],                                                                   // history
    [/\bart\b|\barts\b|design|drawing|painting|illustration/, 'palette'],                     // art / design
    [/language|english|linguist|literature|writing|french|spanish|german/, 'languages'],      // language / English
    [/music/, 'music']                                                                        // music
  ];
  const COURSE_ICON_PREFIX = {
    COMP: 'code', CPSC: 'code', CS: 'code', SENG: 'code', WEB: 'code', INFO: 'code',
    MATH: 'sigma', STAT: 'sigma', CHEM: 'flask-conical', BIOL: 'dna', BIO: 'dna', PHYS: 'atom',
    BUSN: 'briefcase', BUS: 'briefcase', ECON: 'briefcase', ACCT: 'briefcase', HIST: 'landmark',
    ART: 'palette', ARTS: 'palette', DES: 'palette', ENGL: 'languages', LANG: 'languages',
    PSYC: 'brain-circuit', PSY: 'brain-circuit', MUSI: 'music', MUS: 'music'
  };
  function courseIcon(course) {
    const c = course || {};
    const text = `${c.title || ''} ${c.code || ''}`.toLowerCase();
    for (const [re, icon] of COURSE_ICON_RULES) if (re.test(text)) return icon;
    const prefix = String(c.code || '').trim().split(/[\s\d-]+/)[0].toUpperCase();
    return COURSE_ICON_PREFIX[prefix] || 'book-open';
  }
  const iconFor = courseIcon;   // older name

  const coverStyle = (color) => {
    const c = COLORS.includes(color) ? color : 'lavender';
    return `--cover:var(--tai-${c});--cover-ink:var(--tai-${c}-ink)`;
  };

  const courseUrl = (id, tab, extra = {}) => {
    const params = new URLSearchParams({ id, ...(tab ? { tab } : {}), ...extra });
    return url(`pages/student/course.html?${params}`);
  };
  const uploadUrl = (id) => url(`pages/student/course-upload.html${id ? `?id=${encodeURIComponent(id)}` : ''}`);

  const LECTURE_STATUS = {
    uploading:  { label: 'Uploading',       tone: 'powder',   icon: 'upload' },
    extracting: { label: 'Extracting text', tone: 'butter',   icon: 'scan-text' },
    processing: { label: 'Processing',      tone: 'lavender', icon: 'loader' },
    ready:      { label: 'Ready',           tone: 'sage',     icon: 'circle-check' },
    failed:     { label: 'Failed',          tone: 'pink',     icon: 'circle-alert' }
  };

  const scoreTone = (score) => (score == null ? 'outline' : score >= 80 ? 'sage' : score >= 65 ? 'butter' : 'pink');

  T.components.CourseUI = {
    COLORS, COLOR_LABELS, LECTURE_STATUS, courseIcon, iconFor, coverStyle, courseUrl, uploadUrl, scoreTone,

    lectureStatus(status) {
      const s = LECTURE_STATUS[status] || LECTURE_STATUS.processing;
      const busy = ['uploading', 'extracting', 'processing'].includes(status);
      return `<span class="tai-badge tai-badge--${s.tone}${busy ? ' is-busy' : ''}">${T.ui.icon(s.icon)}${escape(s.label)}</span>`;
    },

    scoreBadge(score) {
      return score == null
        ? `<span class="tai-badge tai-badge--outline">Not started</span>`
        : `<span class="tai-badge tai-badge--${scoreTone(score)}">${Math.round(score)}%</span>`;
    },

    /** "Average score 77%" badge (API field: mastery), toned by score; muted when nothing has been attempted. */
    masteryBadge(mastery, { label = 'Average score' } = {}) {
      return mastery == null
        ? `<span class="tai-badge tai-badge--outline" title="No quizzes attempted yet">${escape(label)} —</span>`
        : `<span class="tai-badge tai-badge--${scoreTone(mastery)}" title="Your best result on each quizzed lecture, averaged">${escape(label)} ${Math.round(mastery)}%</span>`;
    },

    /** "3 of 4 lectures quizzed" — what the progress (coverage) number means. */
    coverageText(course) {
      const ready = course.readyLectureCount || 0;
      if (!ready) return 'No ready lectures yet';
      return `${course.attemptedLectureCount || 0} of ${ready} lecture${ready === 1 ? '' : 's'} quizzed`;
    },

    lectureLabel(lecture) {
      return lecture.lectureNumber ? `Lecture ${lecture.lectureNumber}` : 'Lecture';
    },

    lectureMeta(lecture) {
      return [
        lecture.fileName,
        lecture.fileSizeKb ? formatFileSize(lecture.fileSizeKb) : '',
        lecture.pageCount ? `${lecture.pageCount} pages` : ''
      ].filter(Boolean).join(' · ');
    }
  };

  T.components.CourseCard = {
    /**
     * Course card with a pastel cover. The title link stretches over the
     * card; the optional menu (Open / Edit / Delete) sits above it and
     * fires data-course-action buttons for the page to handle.
     */
    render(course, { menu = false, headingLevel = 3 } = {}) {
      const id = escape(course.id);
      const h = `h${headingLevel}`;
      const lectures = course.lectureCount || 0;
      const opened = course.lastAccessedAt ? `Opened ${timeAgo(course.lastAccessedAt).toLowerCase()}` : 'Not opened yet';
      const archived = course.status === 'archived';
      return `
        <article class="tai-course-card h-100${archived ? ' is-archived' : ''}" style="${coverStyle(course.color)}" data-course-id="${id}">
          <div class="tai-course-card__cover">
            <span class="tai-chip">${T.ui.icon('file-text')}${lectures} lecture${lectures === 1 ? '' : 's'}</span>
            ${menu ? '' : `<span class="tai-tile__arrow" aria-hidden="true">${T.ui.icon('arrow-up-right')}</span>`}
            <span class="tai-tile__deco">${T.ui.icon(courseIcon(course))}</span>
          </div>
          ${menu ? `
          <div class="dropdown tai-course-card__menu">
            <button type="button" class="btn btn-icon btn-sm tai-course-card__menu-btn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for ${escape(course.code)}">
              ${T.ui.icon('ellipsis')}
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><a class="dropdown-item" href="${escape(courseUrl(course.id))}">${T.ui.icon('arrow-up-right')}Open</a></li>
              <li><button type="button" class="dropdown-item" data-course-action="edit" data-id="${id}">${T.ui.icon('pencil')}Edit</button></li>
              <li><a class="dropdown-item" href="${escape(uploadUrl(course.id))}">${T.ui.icon('upload')}Upload lecture</a></li>
              <li><hr class="dropdown-divider"></li>
              <li><button type="button" class="dropdown-item text-danger" data-course-action="delete" data-id="${id}">${T.ui.icon('trash-2')}Delete</button></li>
            </ul>
          </div>` : ''}
          <div class="tai-course-card__body">
            <div>
              <div class="tai-course-card__code">${escape(course.code)}${course.term ? ` · ${escape(course.term)}` : ''}${archived ? ' <span class="tai-badge tai-badge--outline tai-badge--sm ms-1">Archived</span>' : ''}</div>
              <${h} class="tai-course-card__title"><a class="stretched-link" href="${escape(courseUrl(course.id))}">${escape(course.title)}</a></${h}>
              <p class="tai-meta tai-truncate mb-0 mt-1">${escape(course.instructor || 'No instructor added')}</p>
            </div>
            <div class="tai-progress-row">
              <div class="tai-progress-row__head">
                <span class="tai-meta tai-truncate">Progress · ${escape(T.components.CourseUI.coverageText(course))}</span>
                <span class="tai-progress-row__value">${course.progress || 0}%</span>
              </div>
              <div class="progress progress-sm" role="progressbar" aria-label="${escape(course.code)} progress: ${escape(T.components.CourseUI.coverageText(course))}" aria-valuenow="${course.progress || 0}" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-bar" data-meter="${course.progress || 0}"></div>
              </div>
            </div>
            <div class="tai-course-card__foot tai-small tai-muted">
              ${T.components.CourseUI.masteryBadge(course.mastery)}
              <span class="tai-truncate">${T.ui.icon('clock', 'icon-xs')} ${escape(opened)}</span>
            </div>
          </div>
        </article>`;
    }
  };
})(window.TutorAI);
