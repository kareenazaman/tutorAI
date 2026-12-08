/**
 * TutorAI — Forgot password (pages/auth/forgot-password.html)
 * PHP: POST /api/auth/forgot-password with { email }.
 * The response is identical whether or not the account exists, so the
 * page never reveals which emails are registered.
 */
document.addEventListener('tutorai:ready', () => {
  'use strict';
  const T = window.TutorAI;
  const V = T.validation;

  const formEl = document.getElementById('forgot-form');
  const submit = formEl.querySelector('[type="submit"]');
  const view = document.querySelector('[data-forgot-view]');
  const success = document.querySelector('[data-forgot-success]');

  const form = V.bind(formEl, {
    email: [V.required('Enter your email address.'), V.email()]
  }, {
    onSubmit: async (values) => {
      T.ui.setButtonLoading(submit, true);
      try {
        const result = await T.api.auth.requestPasswordReset({ email: values.email.trim() }) || {};
        success.querySelector('[data-sent-email]').textContent = values.email.trim();
        showDemoLink(result);
        view.hidden = true;
        success.hidden = false;
        success.focus();
      } catch (err) {
        V.formAlert(formEl, { title: 'Couldn’t send the link', message: err.message });
      } finally {
        T.ui.setButtonLoading(submit, false);
      }
    }
  });

  /**
   * No email server: in demo mode the PHP API returns the reset link and the
   * page shows it (labelled "Demo: email not configured"). Mock mode keeps
   * the fixed ?token=demo link.
   */
  function showDemoLink(result) {
    const box = success.querySelector('[data-demo-reset]');
    const hasLink = success.querySelector('[data-demo-has-link]');
    const noLink = success.querySelector('[data-demo-no-link]');
    if (result.expiresInMinutes) success.querySelector('[data-expires-minutes]').textContent = result.expiresInMinutes;
    if (result.demoResetLink) {
      success.querySelector('[data-demo-reset-link]').href = T.utils.url(result.demoResetLink);
      hasLink.hidden = false; noLink.hidden = true; box.hidden = false;
    } else if (T.config.realServices && T.config.realServices.auth) {
      hasLink.hidden = true; noLink.hidden = false; box.hidden = false;
    }
  }

  success.querySelector('[data-action="try-again"]').addEventListener('click', () => {
    form.reset();
    success.hidden = true;
    view.hidden = false;
    formEl.elements.email.focus();
  });

  formEl.elements.email.focus();
});
