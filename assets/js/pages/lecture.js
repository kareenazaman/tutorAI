/**
 * TutorAI — Lecture workspace (pages/student/lecture.html?id=lec_3003&page=2)
 * ------------------------------------------------------------------
 * ≥1200px  three panels: lectures (compact header; collapsible, remembered) · document viewer · study tools
 *          (one "Study tools" card of compact rows; the quiz options open in a popover under its button)
 * 992–1199 lectures become a dropdown; viewer + tools side by side
 * 768–991  dropdown; tools below the viewer
 * <768     viewer full width; lectures and tools open as bottom sheets
 *          (Bootstrap responsive offcanvas: offcanvas-xl / offcanvas-md)
 *
 * Data: lectures.get / lectures.pages / lectures.list (course list),
 * ai.summarize / ai.studyNotes / ai.generateQuiz. Saved summaries and notes
 * come back with the lecture.
 *
 * Centre views (tabs above the viewer, ?view=document|summary|notes):
 * Document · Summary · Study notes — the last two appear once generated.
 * The right panel only has the tool buttons (and their AI "thinking" state).
 * When a NEW summary / notes finishes, a small card flies from the clicked
 * button to its tab (FLIP + Web Animations API), the tab pops in and the
 * result fades up. Regenerating or opening a saved one just switches tab
 * with the fade. No animation at all with reduced motion (OS or Settings).
 * Citation links inside results (lecture.html?id=…&page=…) switch to the
 * Document view at that page when they point at this lecture.
 */
document.addEventListener('tutorai:ready', async () => {
  'use strict';
  const T = window.TutorAI;
  const UI = T.components.CourseUI;
  const MD = T.markdown;
  const { $, $$, escape, url, timeAgo, formatDate, formatFileSize, storage } = T.utils;

  const root = document.querySelector('[data-lecture-root]');
  const live = document.querySelector('[data-live]');
  const params = new URLSearchParams(window.location.search);
  const lectureId = params.get('id');
  const ZOOM_KEY = 'tai.viewer.zoom';
  const SHEET_W = 640;

  let lecture = null, pages = [], courseLectures = [], generated = false;
  let page = 1;
  let zoomPref = storage.get(ZOOM_KEY, 'fit');   // 'fit' or a number 0.5–2

  const announce = (msg) => { live.textContent = ''; setTimeout(() => { live.textContent = msg; }, 30); };
  const lectureUrl = (id, p) => url(`pages/student/lecture.html?id=${encodeURIComponent(id)}${p ? `&page=${p}` : ''}`);

  function empty({ icon, tone, title, text, actions, crumbs }) {
    if (crumbs) T.shell.setCrumbs(crumbs);
    root.innerHTML = `<div class="tai-card">${T.ui.emptyState({ icon, tone, title, text, actions })}</div>`;
    T.ui.icons(root);
  }

  /* ---- Load ---------------------------------------------------------------- */
  if (!lectureId) {
    empty({ icon: 'file-search', tone: 'butter', title: 'No lecture selected', text: 'Open a lecture from one of your courses.',
      actions: [{ label: 'Go to My Courses', icon: 'arrow-left', href: url('pages/student/courses.html') }],
      crumbs: [{ label: 'My Courses', href: url('pages/student/courses.html') }, { label: 'Lecture' }] });
    return;
  }
  try {
    lecture = await T.api.lectures.get(lectureId);
  } catch (err) {
    empty({ icon: 'file-x', tone: 'butter', title: err.status === 404 ? 'Lecture not found' : 'We couldn’t load this lecture',
      text: err.status === 404 ? 'This lecture doesn’t exist, or it was deleted with its course.' : err.message,
      actions: [{ label: 'Go to My Courses', icon: 'arrow-left', href: url('pages/student/courses.html') }],
      crumbs: [{ label: 'My Courses', href: url('pages/student/courses.html') }, { label: 'Lecture not found' }] });
    return;
  }
  const course = lecture.course;
  T.shell.setCrumbs([
    { label: 'My Courses', href: url('pages/student/courses.html') },
    { label: course.code, href: UI.courseUrl(course.id) },
    { label: lecture.title }
  ]);
  document.title = `${lecture.title} · ${course.code} · TutorAI`;

  if (lecture.status !== 'ready') {
    const s = UI.LECTURE_STATUS[lecture.status] || {};
    empty({
      icon: lecture.status === 'failed' ? 'file-x' : 'loader', tone: lecture.status === 'failed' ? 'pink' : 'powder',
      title: lecture.status === 'failed' ? 'This lecture couldn’t be processed' : 'This lecture isn’t ready yet',
      text: lecture.status === 'failed'
        ? `“${lecture.title}” failed during processing, so there’s no text to show. Upload the PDF again.`
        : `“${lecture.title}” is still ${String(s.label || 'processing').toLowerCase()}. It can be opened once it’s ready.`,
      actions: [
        { label: `Back to ${course.code} lectures`, icon: 'arrow-left', variant: 'secondary', href: UI.courseUrl(course.id, 'lectures') },
        ...(lecture.status === 'failed' ? [{ label: 'Upload again', icon: 'upload', href: UI.uploadUrl(course.id) }] : [])
      ]
    });
    return;
  }

  try {
    const [content, list] = await Promise.all([T.api.lectures.pages(lectureId), T.api.lectures.list(course.id)]);
    pages = content.pages;
    generated = content.generated;
    courseLectures = list.sort((a, b) => (a.lectureNumber || 999) - (b.lectureNumber || 999) || a.uploadedAt.localeCompare(b.uploadedAt));
  } catch (err) {
    empty({ icon: 'circle-alert', tone: 'pink', title: 'We couldn’t load the lecture text', text: err.message,
      actions: [{ label: 'Try again', icon: 'refresh-cw', href: lectureUrl(lectureId) }] });
    return;
  }
  T.api.courses.markAccessed(course.id).catch(() => {});
  T.api.lectures.markViewed(lecture.id).catch(() => {});   // activity log → study activity chart
  if (!pages.length) {
    empty({ icon: 'file-question', tone: 'butter', title: 'No text was extracted', text: 'This lecture has no readable pages yet.',
      actions: [{ label: `Back to ${course.code}`, href: UI.courseUrl(course.id, 'lectures') }] });
    return;
  }
  page = Math.min(pages.length, Math.max(1, parseInt(params.get('page'), 10) || 1));

  /* ---- Markup -------------------------------------------------------------- */
  const label = UI.lectureLabel(lecture);

  function lectureList() {
    return `<ul class="lw-lectures">${courseLectures.map(l => {
      const current = l.id === lecture.id;
      const inner = `<span class="lw-lectures__num">${l.lectureNumber || '–'}</span><span class="lw-lectures__title">${escape(l.title)}</span>`;
      if (l.status !== 'ready') {
        return `<li><div class="lw-lectures__item is-disabled" aria-disabled="true" title="Not ready — ${escape((UI.LECTURE_STATUS[l.status] || {}).label || l.status)}">${inner}${UI.lectureStatus(l.status)}</div></li>`;
      }
      return `<li><a class="lw-lectures__item${current ? ' is-active' : ''}" href="${escape(lectureUrl(l.id))}"${current ? ' aria-current="page"' : ''}>${inner}</a></li>`;
    }).join('')}</ul>`;
  }

  function lectureSelect() {
    return `
      <label class="visually-hidden" for="lw-select">Lecture</label>
      <select id="lw-select" class="form-select">${courseLectures.map(l =>
        `<option value="${escape(l.id)}"${l.id === lecture.id ? ' selected' : ''}${l.status !== 'ready' ? ' disabled' : ''}>${escape(UI.lectureLabel(l))}: ${escape(l.title)}${l.status !== 'ready' ? ` (${escape((UI.LECTURE_STATUS[l.status] || {}).label || l.status)})` : ''}</option>`).join('')}
      </select>`;
  }

  /** The two generated views. */
  const TOOLS = {
    summary: { name: 'Summary', icon: 'sparkles', tone: 'lavender', subtitle: 'Key points with page references', generate: 'Generate summary', open: 'Open summary', action: 'summarize' },
    notes: { name: 'Study notes', icon: 'notebook-pen', tone: 'powder', subtitle: 'Key terms and page-by-page notes', generate: 'Create study notes', open: 'Open study notes', action: 'notes' }
  };

  /**
   * One "Study tools" card of compact rows: icon + name (description as a tooltip) + a small
   * right-aligned action. The quiz options open in a small popover under the quiz row's button.
   */
  function toolsHtml() {
    const rowLabel = (icon, tone, name, tip) => `<span class="lw-row__label" title="${escape(tip)}">
        <span class="tai-icon-tile tai-icon-tile--${tone} lw-row__icon">${T.ui.icon(icon)}</span><span class="lw-row__name">${escape(name)}</span></span>`;
    return `
      <section class="tai-card lw-study" aria-labelledby="lw-study-title">
        <h2 class="lw-study__title d-none d-md-block" id="lw-study-title">Study tools</h2>
        <ul class="lw-rows">
          ${['summary', 'notes'].map(kind => `
          <li class="lw-row">
            ${rowLabel(TOOLS[kind].icon, TOOLS[kind].tone, TOOLS[kind].name, TOOLS[kind].subtitle)}
            <div class="lw-row__action" data-tool="${kind}"></div>
            <div class="lw-row__error" data-tool-error="${kind}"></div>
          </li>`).join('')}
          <li class="lw-row lw-row--quiz">
            ${rowLabel('list-checks', 'sage', 'Practice quiz', 'Preview it, then take it — results count towards your average score')}
            <div class="lw-row__action">
              <button type="button" class="btn btn-soft btn-sm" data-action="quiz-popover" aria-expanded="false" aria-controls="lw-quiz-pop" aria-label="Generate a practice quiz">${T.ui.icon('wand-sparkles')}<span>Generate</span></button>
            </div>
            <div class="lw-pop" id="lw-quiz-pop" role="dialog" aria-label="Practice quiz options" hidden>
              <form class="lw-quiz-form" id="quiz-form" action="/lectures/${escape(lecture.id)}/quiz" method="post" novalidate>
                <div data-form-status></div>
                <fieldset class="mb-2">
                  <legend class="lw-pop__label">Questions</legend>
                  <div class="lw-choice">
                    <label><input type="radio" name="count" value="5" checked><span>5</span></label>
                    <label><input type="radio" name="count" value="10"><span>10</span></label>
                  </div>
                </fieldset>
                <div class="mb-3">
                  <label class="lw-pop__label" for="quiz-difficulty">Difficulty</label>
                  <select id="quiz-difficulty" name="difficulty" class="form-select form-select-sm">
                    <option value="easy">Easy — match ideas to sections</option>
                    <option value="medium" selected>Medium — a mix</option>
                    <option value="hard">Hard — recall key terms</option>
                  </select>
                </div>
                <button type="submit" class="btn btn-primary btn-sm w-100">${T.ui.icon('wand-sparkles')}<span>Generate quiz</span></button>
              </form>
            </div>
          </li>
          <li class="lw-row lw-row--link">
            <a class="lw-row__link" href="${escape(url(`pages/student/ai-tutor.html?course=${encodeURIComponent(course.id)}&lecture=${encodeURIComponent(lecture.id)}`))}" title="Answers cite pages from ${escape(label)} only">
              <span class="tai-icon-tile tai-icon-tile--lavender lw-row__icon">${T.ui.icon('message-circle')}</span><span class="lw-row__name">Ask AI Tutor</span>
              <span class="lw-row__arrow">${T.ui.icon('arrow-up-right')}</span>
            </a>
          </li>
        </ul>
        <div class="lw-study__quizzes" data-tool="quiz"></div>
      </section>`;
  }

  root.innerHTML = `
    <div class="lw">
      <aside class="lw-left offcanvas-xl offcanvas-bottom" id="lw-lectures" tabindex="-1" aria-labelledby="lw-lectures-title">
        <div class="offcanvas-header">
          <h2 class="offcanvas-title h6 mb-0" id="lw-lectures-title">Lectures in ${escape(course.code)}</h2>
          <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#lw-lectures" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
          <div class="lw-panel">
            <div class="lw-left__head">
              <a class="lw-course" href="${escape(UI.courseUrl(course.id, 'lectures'))}" title="${escape(course.code)}: ${escape(course.title)}">
                <span class="lw-course__code" style="${UI.coverStyle(course.color)}">${escape(course.code)}</span>
                <span class="lw-course__title">${escape(course.title)}</span>
              </a>
              <button type="button" class="btn btn-ghost btn-icon btn-sm lw-collapse" data-action="toggle-left" aria-expanded="true" aria-controls="lw-lectures-nav" aria-label="Hide lecture list" title="Hide lecture list">${T.ui.icon('panel-left-close')}</button>
            </div>
            <nav id="lw-lectures-nav" aria-label="Lectures in ${escape(course.code)}">${lectureList()}</nav>
          </div>
        </div>
      </aside>

      <section class="lw-center" aria-labelledby="lw-title">
        <header class="lw-head">
          <span class="tai-eyebrow">${escape(course.code)} · ${escape(label)}</span>
          <h1 class="lw-head__title" id="lw-title">${escape(lecture.title)}</h1>
          ${lecture.description ? `<p class="tai-meta mb-0">${escape(lecture.description)}</p>` : ''}
          <div class="lw-head__switch d-none d-md-block d-xl-none mt-3">${lectureSelect()}</div>
          <div class="d-flex gap-2 mt-3 d-md-none">
            <button type="button" class="btn btn-secondary btn-sm flex-fill" data-bs-toggle="offcanvas" data-bs-target="#lw-lectures" aria-controls="lw-lectures">${T.ui.icon('list')}<span>Lectures</span></button>
            <button type="button" class="btn btn-soft btn-sm flex-fill" data-bs-toggle="offcanvas" data-bs-target="#lw-tools" aria-controls="lw-tools">${T.ui.icon('sparkles')}<span>Study tools</span></button>
          </div>
        </header>

        <div class="lw-tabbar">
          <div class="tai-segmented lw-tabs" data-segmented role="tablist" aria-label="Lecture views" data-tabs>
            <button type="button" class="tai-segmented__item active" role="tab" id="lw-tab-document" aria-selected="true" aria-controls="lw-view-document" data-action="view" data-view="document">${T.ui.icon('file-text')}<span>Document</span></button>
            ${['summary', 'notes'].map(kind => `<button type="button" class="tai-segmented__item" role="tab" id="lw-tab-${kind}" aria-selected="false" aria-controls="lw-view-${kind}" tabindex="-1" data-action="view" data-view="${kind}" hidden>${T.ui.icon(TOOLS[kind].icon)}<span>${TOOLS[kind].name}</span></button>`).join('')}
          </div>
          <button type="button" class="btn btn-ghost btn-icon btn-sm lw-focus-btn" data-action="focus" aria-pressed="false" aria-label="Focus mode" title="Focus mode">${T.ui.icon('maximize-2')}</button>
        </div>

        <div class="lw-view" id="lw-view-document" role="tabpanel" aria-labelledby="lw-tab-document" data-view-panel="document">
        <div class="tai-card tai-card--flush lw-viewer">
          <div class="lw-viewer__bar">
            <span class="tai-badge tai-badge--butter" title="TutorAI shows the text it extracted, not the original PDF layout">${T.ui.icon('scan-text')}Extracted text</span>
            <div class="lw-viewer__controls">
              <div class="lw-pager" role="group" aria-label="Page navigation">
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-action="prev" aria-label="Previous page">${T.ui.icon('chevron-left')}</button>
                <label class="lw-pager__label" for="lw-page">Page</label>
                <input id="lw-page" class="form-control form-control-sm lw-pager__input" type="number" min="1" max="${pages.length}" value="${page}" inputmode="numeric" aria-describedby="lw-page-total">
                <span id="lw-page-total" class="lw-pager__label">of ${pages.length}</span>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-action="next" aria-label="Next page">${T.ui.icon('chevron-right')}</button>
              </div>
              <div class="lw-zoom" role="group" aria-label="Zoom">
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-action="zoom-out" aria-label="Zoom out">${T.ui.icon('minus')}</button>
                <span class="lw-zoom__value" data-zoom-value aria-live="polite">100%</span>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-action="zoom-in" aria-label="Zoom in">${T.ui.icon('plus')}</button>
                <button type="button" class="btn btn-ghost btn-sm" data-action="zoom-fit" aria-pressed="false">Fit</button>
              </div>
            </div>
          </div>
          <div class="lw-stage" data-stage tabindex="0" aria-label="Lecture page. Use the left and right arrow keys to change page.">
            <article class="lw-sheet" data-sheet></article>
          </div>
        </div>

        <section class="tai-card lw-info" aria-labelledby="lw-info-title">
          <h2 class="tai-card__title mb-3" id="lw-info-title">Document info</h2>
          <dl class="lw-info__grid">
            <div><dt>File name</dt><dd class="text-break">${escape(lecture.fileName)}</dd></div>
            <div><dt>Size</dt><dd>${escape(formatFileSize(lecture.fileSizeKb))}</dd></div>
            <div><dt>Pages</dt><dd>${pages.length}</dd></div>
            <div><dt>Uploaded</dt><dd>${escape(formatDate(lecture.uploadedAt))}</dd></div>
            <div><dt>Status</dt><dd>${UI.lectureStatus(lecture.status)}</dd></div>
          </dl>
          ${generated ? `<div class="alert alert-warning mt-3 mb-0" role="note">${T.ui.icon('flask-conical')}<div class="alert-body"><p class="alert-title">Demo content</p><p>This lecture was uploaded in demo mode, so its pages are generated placeholders, not text from your PDF.</p></div></div>` : ''}
        </section>
        </div>

        ${['summary', 'notes'].map(kind => `<section class="tai-card lw-view lw-result-view" id="lw-view-${kind}" role="tabpanel" aria-labelledby="lw-tab-${kind}" tabindex="-1" data-view-panel="${kind}" hidden></section>`).join('')}
      </section>

      <aside class="lw-right offcanvas-md offcanvas-bottom" id="lw-tools" tabindex="-1" aria-labelledby="lw-tools-title">
        <div class="offcanvas-header">
          <h2 class="offcanvas-title h6 mb-0" id="lw-tools-title">Study tools</h2>
          <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#lw-tools" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
          <div class="lw-tools">${toolsHtml()}</div>
        </div>
      </aside>
    </div>`;
  T.ui.enhance(root);

  const stage = $('[data-stage]', root);
  const sheet = $('[data-sheet]', root);
  const pageInput = document.getElementById('lw-page');

  /* ---- Viewer -------------------------------------------------------------- */
  function renderPage({ focus = false, flash = false } = {}) {
    const pg = pages[page - 1];
    sheet.innerHTML = `
      <div class="lw-sheet__meta"><span>${escape(course.code)} · ${escape(label)}</span><span>${page} / ${pages.length}</span></div>
      ${generated ? `<p class="lw-sheet__demo">${T.ui.icon('flask-conical')} Demo placeholder page</p>` : ''}
      <h2 class="lw-sheet__heading">${escape(pg.heading)}</h2>
      <div class="tai-prose lw-sheet__body">${MD.renderMarkdown(pg.text)}</div>
      <div class="lw-sheet__foot">${page}</div>`;
    T.ui.icons(sheet);
    pageInput.value = page;
    $('[data-action="prev"]', root).disabled = page <= 1;
    $('[data-action="next"]', root).disabled = page >= pages.length;
    const p = new URLSearchParams(window.location.search);
    p.set('id', lecture.id); p.set('page', page);
    history.replaceState(null, '', `${window.location.pathname}?${p}`);
    stage.scrollTop = 0;
    if (flash) { sheet.classList.remove('is-flash'); void sheet.offsetWidth; sheet.classList.add('is-flash'); }
    if (focus) stage.focus({ preventScroll: true });
  }

  function goToPage(n, opts = {}) {
    const next = Math.min(pages.length, Math.max(1, parseInt(n, 10) || 1));
    if (next === page && !opts.force) { pageInput.value = page; return; }
    page = next;
    renderPage(opts);
    announce(`Page ${page} of ${pages.length}: ${pages[page - 1].heading}`);
  }

  function applyZoom() {
    const sheetW = parseFloat(getComputedStyle(stage).getPropertyValue('--sheet-w')) || SHEET_W;
    const pad = parseFloat(getComputedStyle(stage).paddingLeft) * 2 || 32;
    const fitValue = Math.min(2, Math.max(0.5, (stage.clientWidth - pad - 2) / sheetW));
    const z = zoomPref === 'fit' ? fitValue : Math.min(2, Math.max(0.5, +zoomPref || 1));
    stage.style.setProperty('--zoom', z.toFixed(3));
    $('[data-zoom-value]', root).textContent = `${Math.round(z * 100)}%`;
    $('[data-action="zoom-fit"]', root).setAttribute('aria-pressed', String(zoomPref === 'fit'));
    $('[data-action="zoom-out"]', root).disabled = z <= 0.5;
    $('[data-action="zoom-in"]', root).disabled = z >= 2;
    return z;
  }
  function setZoom(next) {
    zoomPref = next === 'fit' ? 'fit' : Math.round(Math.min(2, Math.max(0.5, next)) * 10) / 10;
    storage.set(ZOOM_KEY, zoomPref);
    applyZoom();
  }
  const currentZoom = () => parseFloat(stage.style.getPropertyValue('--zoom')) || 1;

  pageInput.addEventListener('change', () => goToPage(pageInput.value));
  pageInput.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); goToPage(pageInput.value); } });
  stage.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowRight' || e.key === 'PageDown') { e.preventDefault(); goToPage(page + 1, { focus: true }); }
    else if (e.key === 'ArrowLeft' || e.key === 'PageUp') { e.preventDefault(); goToPage(page - 1, { focus: true }); }
  });
  window.addEventListener('resize', T.utils.debounce(() => { if (zoomPref === 'fit') applyZoom(); }, 120));
  const select = document.getElementById('lw-select');
  if (select) select.addEventListener('change', () => { window.location.href = lectureUrl(select.value); });

  /* ---- Views (tabs above the viewer) -------------------------------------- */
  const results = { summary: lecture.summary || null, notes: lecture.notes || null };
  const busy = { summary: false, notes: false };
  const failed = { summary: null, notes: null };
  let view = 'document';
  const tabsEl = $('[data-tabs]', root);
  const tabFor = (v) => document.getElementById(`lw-tab-${v}`);
  const panelFor = (v) => document.getElementById(`lw-view-${v}`);
  const reduced = () => T.utils.reducedMotion();
  const EASE_OUT = 'cubic-bezier(0.2, 0.8, 0.2, 1)';

  /** The view has its own title, so a heading on the first line of the Markdown isn't shown again (Copy/Download keep it). */
  const withoutLeadingTitle = (md) => String(md || '').replace(/^\s*#{1,6}[ \t]+[^\n]*\n+/, '');

  /** Saved result → full-width view with Markdown, Copy, Download .md, Regenerate. */
  function renderResult(kind) {
    const r = results[kind];
    const panel = panelFor(kind);
    if (!r) { panel.innerHTML = ''; return; }
    const demo = !(r.model && r.model !== 'demo');
    panel.innerHTML = `
      <header class="lw-result-view__head">
        <span class="tai-icon-tile tai-icon-tile--${TOOLS[kind].tone}">${T.ui.icon(TOOLS[kind].icon)}</span>
        <div class="min-w-0">
          <h2 class="tai-card__title mb-0">${TOOLS[kind].name}</h2>
          <p class="tai-card__subtitle mb-0">${escape(label)} · ${demo ? '<span class="tai-badge tai-badge--outline tai-badge--sm me-1">Demo response</span>' : ''}${kind === 'summary' ? 'Generated' : 'Created'} ${escape(timeAgo(r.createdAt).toLowerCase())}</p>
        </div>
      </header>
      <div class="tai-prose lw-result">${MD.renderMarkdown(withoutLeadingTitle(r.content))}</div>
      <div class="lw-result__actions">
        <button type="button" class="btn btn-secondary btn-sm" data-action="copy-result" data-kind="${kind}">${T.ui.icon('copy')}<span>Copy</span></button>
        <button type="button" class="btn btn-secondary btn-sm" data-action="download-result" data-kind="${kind}">${T.ui.icon('download')}<span>Download .md</span></button>
        <button type="button" class="btn btn-ghost btn-sm" data-action="${TOOLS[kind].action}">${T.ui.icon('refresh-cw')}<span>Regenerate</span></button>
      </div>`;
    T.ui.icons(panel);
  }

  /**
   * Right panel: only the buttons. While the AI works, the button itself shows the "thinking"
   * state (same size, so nothing below moves); an error adds a Try again box.
   */
  function renderTool(kind) {
    const el = toolEl(kind);
    const errEl = $(`[data-tool-error="${kind}"]`, root);
    const t = TOOLS[kind];
    const has = !!results[kind];
    const reading = `Reading ${pages.length} page${pages.length === 1 ? '' : 's'}…`;
    const thinking = `<button type="button" class="btn btn-soft btn-sm lw-busy" disabled aria-busy="true" title="${reading}">
        <span class="lw-thinking__dots" aria-hidden="true"><i></i><i></i><i></i></span><span aria-hidden="true">Reading…</span><span class="visually-hidden">${reading}</span></button>`;
    el.innerHTML = `
      <div class="lw-tool__buttons" ${busy[kind] ? 'role="status"' : ''}>
        ${busy[kind] ? thinking : has
          ? `<button type="button" class="btn btn-soft btn-sm" data-action="view" data-view="${kind}" aria-label="${t.open}">${T.ui.icon('panel-top-open')}<span>Open</span></button>
             <button type="button" class="btn btn-ghost btn-icon btn-sm" data-action="${t.action}" aria-label="Regenerate ${t.name.toLowerCase()}" title="Regenerate">${T.ui.icon('refresh-cw')}</button>`
          : `<button type="button" class="btn btn-soft btn-sm" data-action="${t.action}" aria-label="${t.generate}">${T.ui.icon('wand-sparkles')}<span>Generate</span></button>`}
      </div>`;
    errEl.innerHTML = failed[kind]
      ? `<div class="alert alert-danger lw-row__alert mb-0" role="alert">${T.ui.icon('circle-alert')}<div class="alert-body"><p class="alert-title">Something went wrong</p><p>${escape(failed[kind])}</p>
          <button type="button" class="btn btn-secondary btn-sm mt-2" data-action="${t.action}">${T.ui.icon('rotate-ccw')}<span>Try again</span></button></div></div>`
      : '';
    T.ui.icons(el);
    T.ui.icons(errEl);
  }

  /** Switch the centre view. fade: the 300 ms fade + 12 px slide up (never with reduced motion). */
  function setView(next, { fade = true, focusTab = false } = {}) {
    if (next !== 'document' && !results[next]) next = 'document';
    view = next;
    ['document', 'summary', 'notes'].forEach(v => {
      const tab = tabFor(v); const panel = panelFor(v); const on = v === next;
      tab.classList.toggle('active', on);   // the segmented control's sliding indicator follows .active
      tab.setAttribute('aria-selected', String(on));
      tab.tabIndex = on ? 0 : -1;
      panel.hidden = !on;
    });
    const p = new URLSearchParams(window.location.search);
    if (next === 'document') p.delete('view'); else p.set('view', next);
    history.replaceState(null, '', `${window.location.pathname}?${p}`);
    keepTabInStrip(tabFor(next));
    if (focusTab) tabFor(next).focus();
    if (next === 'document' && zoomPref === 'fit') applyZoom();
    if (fade && !reduced()) {
      panelFor(next).animate([{ opacity: 0, transform: 'translateY(12px)' }, { opacity: 1, transform: 'none' }], { duration: 300, easing: EASE_OUT });
    }
  }

  /** Mobile: the tab strip scrolls sideways — keep the given tab inside it (no page scroll). */
  function keepTabInStrip(tab) {
    const left = tab.offsetLeft - tabsEl.offsetLeft;
    if (left < tabsEl.scrollLeft) tabsEl.scrollLeft = left - 8;
    else if (left + tab.offsetWidth > tabsEl.scrollLeft + tabsEl.clientWidth) tabsEl.scrollLeft = left + tab.offsetWidth - tabsEl.clientWidth + 8;
  }

  /** Spring-like progress (gentle overshoot, settles at 1). */
  const springy = (t) => { const c = 1.15; return 1 + (c + 1) * Math.pow(t - 1, 3) + c * Math.pow(t - 1, 2); };

  /**
   * FLIP flight: a small card with the tool's icon and name is placed at the tab (Last),
   * inverted to the clicked button (First), then played back along a gentle arc while it
   * shrinks into the tab. Resolves when it has landed.
   */
  function flyToTab(kind, first) {
    const tab = tabFor(kind);
    // The tabs must be on screen (e.g. tools below the viewer, or the mobile sheet)
    const topbar = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--tai-topbar-h')) || 64;
    const r0 = tabsEl.getBoundingClientRect();
    // 'instant', not 'auto': Bootstrap sets :root { scroll-behavior: smooth }, and the tab must be measured after the scroll
    if (r0.top < topbar + 8 || r0.bottom > window.innerHeight - 8) tabsEl.scrollIntoView({ block: 'center', behavior: 'instant' });
    keepTabInStrip(tab);
    const last = tab.getBoundingClientRect();
    const firstX = (first.fixed ? first.left : first.left - window.scrollX) + first.width / 2;
    const firstY = (first.fixed ? first.top : first.top - window.scrollY) + first.height / 2;

    const card = document.createElement('div');
    card.className = 'lw-fly';
    card.setAttribute('aria-hidden', 'true');
    card.innerHTML = `<span class="tai-icon-tile tai-icon-tile--${TOOLS[kind].tone}">${T.ui.icon(TOOLS[kind].icon)}</span><span>${TOOLS[kind].name}</span>`;
    document.body.appendChild(card);
    T.ui.icons(card);
    const cw = card.offsetWidth, ch = card.offsetHeight;
    // Last: centred on the tab
    const lastX = last.left + last.width / 2, lastY = last.top + last.height / 2;
    card.style.left = `${lastX - cw / 2}px`;
    card.style.top = `${lastY - ch / 2}px`;
    // Invert: from the button's centre; arc control point above the straight line
    const dx = firstX - lastX, dy = firstY - lastY;
    const lift = Math.min(140, Math.hypot(dx, dy) * 0.35);
    const cx = dx / 2, cy = Math.min(dy, 0) / 2 - lift;
    const endScale = Math.min(1, last.height / ch, last.width / cw);
    const frames = [];
    const N = 24;
    for (let i = 0; i <= N; i++) {
      const lin = i / N;
      const t = springy(lin);                        // time → progress (overshoots a little, settles)
      const u = 1 - t;
      const x = u * u * dx + 2 * u * t * cx;         // quadratic Bézier from (dx,dy) via (cx,cy) to (0,0)
      const y = u * u * dy + 2 * u * t * cy;
      const scale = 1 + (endScale - 1) * Math.min(1, Math.max(0, t));
      frames.push({ offset: lin, transform: `translate(${x.toFixed(1)}px, ${y.toFixed(1)}px) scale(${scale.toFixed(3)})`, opacity: lin < 0.08 ? lin / 0.08 : lin > 0.9 ? 1 - (lin - 0.9) / 0.1 * 0.6 : 1 });
    }
    return new Promise((resolve) => {
      const anim = card.animate(frames, { duration: 550, easing: 'linear', fill: 'forwards' });
      const done = () => { card.remove(); resolve(); };
      anim.onfinish = done;
      anim.oncancel = done;
    });
  }

  /** A newly generated result: fly (unless reduced motion), pop the tab in, fade the view up. */
  async function revealNew(kind, first) {
    const tab = tabFor(kind);
    tab.hidden = false;
    if (reduced() || !first) { setView(kind, { fade: false }); return; }
    tab.style.visibility = 'hidden';                 // in the layout (measurable), not yet seen
    await flyToTab(kind, first);
    tab.style.visibility = '';
    tab.animate([{ transform: 'scale(0.8)', opacity: 0 }, { transform: 'scale(1)', opacity: 1 }],
      { duration: 260, easing: 'cubic-bezier(0.34, 1.56, 0.64, 1)' });
    setView(kind, { fade: true });
  }

  async function runTool(kind, sourceBtn) {
    if (busy[kind]) return;
    const isNew = !results[kind];
    // Where the flight starts: the clicked button. Decide now (the button is re-rendered while busy)
    // whether it is a tool button, and whether it sits in the position: fixed mobile sheet.
    const sheet = document.getElementById('lw-tools');
    const fromTool = !!(sourceBtn && sourceBtn.closest('[data-tool], [data-tool-error]'));
    const sheetOpen = () => !!(sheet && sheet.classList.contains('show') && bootstrap.Offcanvas.getInstance(sheet));
    const inSheet = fromTool && sheetOpen() && sheet.contains(sourceBtn);
    const where = (r) => (inSheet
      ? { left: r.left, top: r.top, width: r.width, height: r.height, fixed: true }       // screen position
      : { left: r.left + window.scrollX, top: r.top + window.scrollY, width: r.width, height: r.height });   // page position
    let first = null;
    if (sourceBtn && sourceBtn.isConnected) {
      const r = sourceBtn.getBoundingClientRect();
      if (r.width && r.height) first = where(r);
    }
    busy[kind] = true; failed[kind] = null;
    renderTool(kind);
    try {
      const r = await (kind === 'summary' ? T.api.ai.summarize({ lectureId: lecture.id }) : T.api.ai.studyNotes({ lectureId: lecture.id }));
      results[kind] = r;
      busy[kind] = false;
      renderResult(kind);
      // Re-measure the start right before the flight: the row's button (Open, where Generate was)
      const row = fromTool ? $('.lw-tool__buttons .btn', toolEl(kind)) : null;
      if (row && (!inSheet || sheetOpen())) {
        const r2 = row.getBoundingClientRect();
        if (r2.width && r2.height) first = where(r2);
      }
      const oc = sheet && bootstrap.Offcanvas.getInstance(sheet);
      if (oc && sheet.classList.contains('show')) {
        // Mobile: let the sheet close first (Bootstrap unlocks scrolling and returns focus, which can
        // scroll the page) so the tab is measured where it really is; the card then flies from where
        // the button was in the sheet.
        await new Promise((resolve) => { sheet.addEventListener('hidden.bs.offcanvas', resolve, { once: true }); oc.hide(); setTimeout(resolve, 800); });
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      }
      renderTool(kind);
      announce(`${TOOLS[kind].name} ready.`);
      if (isNew) await revealNew(kind, first);
      else setView(kind, { fade: true });          // regenerate: no flying card
    } catch (err) {
      busy[kind] = false;
      failed[kind] = err.message;
      renderTool(kind);
      announce(err.message);
    }
  }

  function renderQuizzes(quizzes, newId = null) {
    const el = toolEl('quiz');
    if (!quizzes.length) { el.innerHTML = ''; return; }
    el.innerHTML = `
      <p class="tai-eyebrow mb-2">Quizzes using this lecture</p>
      <ul class="tai-row-list">${quizzes.map(q => `
        <li class="tai-row${q.id === newId ? ' is-highlighted' : ''}">
          <div class="tai-row__main">
            <p class="tai-row__title"><a href="${escape(url(q.status === 'completed' ? `pages/student/quiz-results.html?attempt=${encodeURIComponent(q.latestAttemptId)}` : `pages/student/quiz-attempt.html?id=${encodeURIComponent(q.id)}`))}">${escape(q.title)}</a></p>
            <p class="tai-row__meta">${escape(q.questionCount)} questions · ${escape(q.difficulty)} · ${q.status === 'completed' ? `best ${q.bestScore}%` : q.status === 'in_progress' ? 'in progress' : 'not started'}</p>
          </div>
          ${q.source === 'ai' ? `<span class="tai-badge tai-badge--lavender">${T.ui.icon('sparkles')}AI</span>` : ''}
        </li>`).join('')}</ul>`;
    T.ui.icons(el);
  }

  const toolEl = (name) => $(`[data-tool="${name}"]`, root);

  // Quiz form (validation.js keeps it consistent with other forms)
  const quizForm = document.getElementById('quiz-form');
  // Admin setting default_quiz_questions (this form offers 5 or 10)
  T.api.app.settings().then((st) => {
    const c = quizForm.querySelector(`input[name="count"][value="${st.defaultQuizQuestions >= 10 ? 10 : 5}"]`);
    if (c) c.checked = true;
  });
  const quizBtn = $('[type="submit"]', quizForm);
  T.validation.bind(quizForm, {
    count: [(v) => (['5', '10'].includes(String(v)) ? null : 'Choose 5 or 10 questions.')],
    difficulty: [T.validation.required('Choose a difficulty.')]
  }, {
    onSubmit: async (values) => {
      T.ui.setButtonLoading(quizBtn, true);
      try {
        // The shared quiz generator makes a draft; the preview page shows it (answers hidden)
        const draft = await T.api.ai.generateQuiz({ lectureId: lecture.id, options: { count: Number(values.count), difficulty: values.difficulty, types: ['mcq', 'multi', 'true_false'] } });
        announce(`Quiz ready with ${draft.questionCount} questions. Opening the preview…`);
        window.location.href = url(`pages/student/quiz-create.html?draft=${encodeURIComponent(draft.id)}`);
        return;
      } catch (err) {
        T.validation.formAlert(quizForm, { title: 'Couldn’t generate the quiz', message: err.message });
      } finally {
        T.ui.setButtonLoading(quizBtn, false);
      }
    }
  });

  function downloadResult(kind) {
    const r = results[kind];
    const blob = new Blob([r.content], { type: 'text/markdown;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${course.code.replace(/\s+/g, '')}-${lecture.title.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')}-${kind}.md`;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 0);
  }

  root.addEventListener('click', async (e) => {
    // Citation links to this lecture → Document view at that page, in place
    const link = e.target.closest('a[href*="lecture.html"]');
    if (link && !e.metaKey && !e.ctrlKey) {
      const target = new URL(link.getAttribute('href'), window.location.href);
      if (target.searchParams.get('id') === lecture.id) {
        e.preventDefault();
        const tools = bootstrap.Offcanvas.getInstance(document.getElementById('lw-tools'));
        if (tools) tools.hide();
        if (view !== 'document') setView('document', { fade: true });
        goToPage(target.searchParams.get('page'), { flash: true, force: true });
        tabsEl.scrollIntoView({ block: 'nearest', behavior: reduced() ? 'auto' : 'smooth' });
        return;
      }
    }
    const a = e.target.closest('[data-action]');
    if (!a) return;
    const action = a.dataset.action;
    if (action === 'prev') goToPage(page - 1);
    else if (action === 'next') goToPage(page + 1);
    else if (action === 'zoom-in') setZoom(currentZoom() + 0.1);
    else if (action === 'zoom-out') setZoom(currentZoom() - 0.1);
    else if (action === 'zoom-fit') setZoom('fit');
    else if (action === 'view') {
      const v = a.dataset.view;
      const tools = bootstrap.Offcanvas.getInstance(document.getElementById('lw-tools'));
      if (tools && a.closest('#lw-tools')) tools.hide();
      if (v !== view) setView(v, { fade: true });   // opening a saved result: just switch with the fade
    }
    else if (action === 'focus') setFocus(!focusOn);
    else if (action === 'quiz-popover') setQuizPop(quizPop.hidden);
    else if (action === 'toggle-left') setLeftCollapsed(!lw.classList.contains('is-left-collapsed'));
    else if (action === 'summarize') runTool('summary', a);
    else if (action === 'notes') runTool('notes', a);
    else if ((action === 'copy-result') && results[a.dataset.kind]) {
      const ok = await MD.copyText(results[a.dataset.kind].content);
      T.ui.toast({ title: ok ? 'Copied' : 'Couldn’t copy', message: ok ? 'Markdown is on your clipboard.' : 'Select the text and copy it manually.', variant: ok ? 'success' : 'warning' });
    } else if (action === 'download-result' && results[a.dataset.kind]) {
      downloadResult(a.dataset.kind);
    }
  });

  // Tabs: arrow keys move between the visible tabs (WAI-ARIA tabs pattern)
  tabsEl.addEventListener('keydown', (e) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    const tabs = $$('[role="tab"]', tabsEl).filter(t => !t.hidden);
    const i = tabs.indexOf(document.activeElement);
    if (i < 0) return;
    e.preventDefault();
    const next = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    setView(tabs[next].dataset.view, { fade: true, focusTab: true });
  });

  /* ---- Quiz options popover (anchored to the quiz row's Generate button) ---- */
  const quizPop = document.getElementById('lw-quiz-pop');
  const quizPopBtn = $('[data-action="quiz-popover"]', root);
  function setQuizPop(open, { returnFocus = true } = {}) {
    if (open === !quizPop.hidden) return;
    quizPop.hidden = !open;
    quizPopBtn.setAttribute('aria-expanded', String(open));
    if (open) (quizPop.querySelector('input[name="count"]:checked') || quizPop.querySelector('input, select')).focus();
    else if (returnFocus) quizPopBtn.focus();
  }
  quizPop.addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.stopPropagation(); setQuizPop(false); } });
  document.addEventListener('click', (e) => {
    if (!quizPop.hidden && !quizPop.contains(e.target) && !quizPopBtn.contains(e.target)) setQuizPop(false, { returnFocus: false });
  });
  document.getElementById('lw-tools').addEventListener('hide.bs.offcanvas', () => setQuizPop(false, { returnFocus: false }));

  /* ---- Collapsible lecture list (≥1200px): the viewer takes the space ------- */
  const LEFT_KEY = 'tai.lecture.leftCollapsed';
  const lw = $('.lw', root);
  const collapseBtn = $('[data-action="toggle-left"]', root);
  function setLeftCollapsed(collapsed, { save = true } = {}) {
    lw.classList.toggle('is-left-collapsed', collapsed);
    const text = collapsed ? 'Show lecture list' : 'Hide lecture list';
    collapseBtn.setAttribute('aria-expanded', String(!collapsed));
    collapseBtn.setAttribute('aria-label', text);
    collapseBtn.title = text;
    collapseBtn.innerHTML = T.ui.icon(collapsed ? 'panel-left-open' : 'panel-left-close');
    T.ui.icons(collapseBtn);
    if (save) storage.set(LEFT_KEY, collapsed);
  }
  if (storage.get(LEFT_KEY, false) === true) setLeftCollapsed(true, { save: false });
  // Fit zoom follows the viewer's width (window resize, collapsing the list, the grid transition)
  // (next frame, and only when the width changed, so a scrollbar appearing can't start a resize loop)
  if ('ResizeObserver' in window) {
    let lastW = 0, raf = 0;
    new ResizeObserver(() => {
      cancelAnimationFrame(raf);
      raf = requestAnimationFrame(() => {
        if (stage.clientWidth === lastW) return;
        lastW = stage.clientWidth;
        if (zoomPref === 'fit' && view === 'document') applyZoom();
      });
    }).observe(stage);
  }

  /* ---- Focus (reading) mode ------------------------------------------------
   * Hides the app sidebar, topbar, lecture list and Study tools; the tabs, page controls and
   * content fill the screen. Also asks for browser fullscreen when supported (focus mode works
   * without it, e.g. iOS or a denied request). Esc, the Exit focus button or leaving fullscreen
   * restores the layout and the scroll position. Nothing is remembered between visits. */
  let focusOn = false, focusScrollY = 0, focusFullscreen = false;
  const focusBtn = $('[data-action="focus"]', root);
  function setFocus(on) {
    if (on === focusOn) return;
    focusOn = on;
    if (on) {
      focusScrollY = window.scrollY;
      ['lw-tools', 'lw-lectures'].forEach(id => { const oc = bootstrap.Offcanvas.getInstance(document.getElementById(id)); if (oc) oc.hide(); });
      setQuizPop(false, { returnFocus: false });
    }
    document.documentElement.classList.toggle('lw-focus', on);
    focusBtn.setAttribute('aria-pressed', String(on));
    focusBtn.setAttribute('aria-label', on ? 'Exit focus mode' : 'Focus mode');
    focusBtn.title = on ? 'Exit focus (Esc)' : 'Focus mode';
    focusBtn.classList.toggle('btn-icon', !on);
    focusBtn.innerHTML = on ? `${T.ui.icon('minimize-2')}<span>Exit focus</span>` : T.ui.icon('maximize-2');
    T.ui.icons(focusBtn);
    if (on) {
      window.scrollTo({ top: 0, behavior: 'instant' });
      const el = document.documentElement;
      if (document.fullscreenEnabled && el.requestFullscreen) {
        el.requestFullscreen().then(() => { focusFullscreen = !!document.fullscreenElement; }).catch(() => { focusFullscreen = false; });
      }
    } else {
      focusFullscreen = false;
      if (document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(() => {});
      requestAnimationFrame(() => window.scrollTo({ top: focusScrollY, behavior: 'instant' }));
    }
    if (!reduced()) {
      $('.lw-center', root).animate([{ opacity: 0, transform: 'translateY(10px)' }, { opacity: 1, transform: 'none' }], { duration: 280, easing: EASE_OUT });
    }
    announce(on ? 'Focus mode on. Press Escape to exit.' : 'Focus mode off.');
  }
  // Leaving fullscreen (the browser's own Esc, or F11) also leaves focus mode
  document.addEventListener('fullscreenchange', () => {
    if (!document.fullscreenElement && focusOn && focusFullscreen) { focusFullscreen = false; setFocus(false); }
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || !focusOn || e.defaultPrevented) return;
    if (document.querySelector('.modal.show, .offcanvas.show') || !quizPop.hidden) return;   // those close first
    setFocus(false);
  });

  /* ---- Boot ---------------------------------------------------------------- */
  renderPage();
  applyZoom();
  ['summary', 'notes'].forEach(kind => {
    renderTool(kind);
    renderResult(kind);
    tabFor(kind).hidden = !results[kind];
  });
  renderQuizzes(lecture.quizzes);
  setView(params.get('view') || 'document', { fade: false });   // ?view=summary|notes opens a saved result
});
