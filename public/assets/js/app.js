/* No frontend framework, no build step. Server is authoritative for every answer. */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const views = { home: $('view-home'), practice: $('view-practice'), results: $('view-results') };
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const state = { game: null, stats: null, busy: false };
  let lastChoices = { skill: 'mixed', difficulty: 'starter' };

  const labels = {
    mixed: 'Mix it up', addition: 'Addition', subtraction: 'Subtraction',
    multiplication: 'Multiplication', division: 'Division',
    starter: 'Starter', steady: 'Steady', stretch: 'Stretch',
  };
  function changeView(name) {
    Object.entries(views).forEach(([key, node]) => { node.hidden = key !== name; });
    window.scrollTo({ top: 0, behavior: 'instant' });
  }
  function showError(message) {
    $('global-error').textContent = message;
    $('global-error').hidden = false;
  }
  function clearError() { $('global-error').hidden = true; }
  function busy(value) {
    state.busy = value;
    $('start-button').disabled = value;
    $('check-button').disabled = value;
    $('next-button').disabled = value;
  }
  async function api(action, payload) {
    const options = payload === undefined ? { method: 'GET' } : {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(payload),
    };
    const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, { ...options, credentials: 'same-origin' });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const error = new Error(data.error || `Request failed (${response.status})`);
      error.status = response.status; // callers resync on 409
      throw error;
    }
    return data;
  }
  function receive(data) {
    state.game = data.game;
    state.stats = data.stats;
    renderResumeBanner();
    if (state.stats) {
      $('stat-sessions').textContent = state.stats.sessions;
      $('stat-correct').textContent = state.stats.correct;
      $('stat-accuracy').textContent = `${state.stats.accuracy}%`;
    }
  }
  function renderGame({ revealLastFeedback = false } = {}) {
    const game = state.game;
    if (!game) { changeView('home'); return; }
    // Cutover fail-safe: an active game without its persisted question
    // (a legacy non-durable round) must never break the page — treat it
    // as "no resumable round". The backend retires these; this guard is
    // defence in depth.
    if (game.status === 'active' && !game.question) {
      state.game = null; changeView('home'); return;
    }
    lastChoices = { skill: game.skill, difficulty: game.difficulty };
    if (game.status === 'completed' && !revealLastFeedback) { renderResults(); return; }
    $('practice-mode').textContent = `${labels[game.skill]} · ${labels[game.difficulty]}`;
    $('question-number').textContent = `Question ${game.number} of ${game.total}`;
    $('progress-caption').textContent = game.answered ? 'Nicely done' : 'Take your time';
    $('progress-fill').style.width = `${(game.number - (game.answered ? 0 : 1)) / game.total * 100}%`;
    $('question-progress').setAttribute('aria-valuemax', String(game.total));
    $('question-progress').setAttribute('aria-valuenow', String(game.number - (game.answered ? 0 : 1)));
    // textContent: never write server text as HTML.
    $('question-expression').textContent = `${game.question.expression} = ?`;
    $('hint-text').textContent = game.question.hint;
    $('hint-text').hidden = true;
    $('hint-toggle').setAttribute('aria-expanded', 'false');
    $('answer-form').hidden = game.answered;
    $('hint-toggle').hidden = game.answered;
    $('feedback').hidden = !game.answered;
    $('next-button').hidden = !game.answered;
    if (game.answered && game.feedback) {
      $('feedback').classList.toggle('incorrect', !game.feedback.correct);
      $('feedback-heading').textContent = game.feedback.message;
      $('feedback-detail').textContent = game.feedback.correct
        ? game.feedback.explanation
        : `The answer is ${game.feedback.answer}. ${game.feedback.explanation}`;
      $('next-button').textContent = game.status === 'completed' ? 'See my results →' : 'Next question →';
    } else {
      $('answer-input').value = '';
    }
    changeView('practice');
    if (game.answered) $('next-button').focus();
    else $('answer-input').focus();
  }
  function renderResults() {
    const game = state.game;
    $('result-score').firstChild.textContent = String(game.correct);
    $('result-score').querySelector('span').textContent = `/${game.total}`;
    $('result-message').textContent = game.correct === game.total
      ? 'Amazing focus! You solved every question.'
      : game.correct >= 7 ? 'Great effort! You are building strong maths skills.'
      : 'Well done for practising. Try another round and watch yourself grow!';
    changeView('results');
    $('play-again').focus();
  }
  async function run(action, payload, callback) {
    if (state.busy) return;
    clearError(); busy(true);
    try { receive(await api(action, payload)); callback?.(); }
    catch (error) {
      showError(error.message || 'Something went wrong.');
      // A 409 means our view is out of date (another tab, a retried
      // answer, a moved round). Resync from the database truth instead
      // of leaving the screen inconsistent.
      if (error.status === 409) {
        try { receive(await api('state')); renderGame(); } catch { /* keep the error visible */ }
      }
    }
    finally { busy(false); }
  }
  // The home screen never silently abandons a round: an active round
  // shows a Resume card; starting a new one asks first.
  function renderResumeBanner() {
    const banner = $('resume-banner');
    const active = state.game && state.game.status === 'active';
    banner.hidden = !active;
    if (active) {
      $('resume-text').textContent = `You have a round in progress — question ${state.game.number} of ${state.game.total}.`;
    }
  }
  $('setup-form').addEventListener('submit', (event) => {
    event.preventDefault();
    const fd = new FormData(event.currentTarget);
    lastChoices = { skill: fd.get('skill'), difficulty: fd.get('difficulty') };
    if (state.game && state.game.status === 'active'
        && !window.confirm('Starting a new round will end your round in progress. Start anyway?')) return;
    run('start', lastChoices, () => renderGame());
  });
  $('answer-form').addEventListener('submit', (event) => {
    event.preventDefault();
    const raw = $('answer-input').value.trim();
    if (!/^-?\d{1,6}$/.test(raw)) { showError('Please enter a whole number (up to six digits).'); return; }
    run('answer', { question_id: state.game.question.id, answer: Number(raw) }, () => renderGame({ revealLastFeedback: true }));
  });
  $('next-button').addEventListener('click', () => {
    if (state.game?.status === 'completed') { renderResults(); return; }
    run('next', { question_id: state.game.question.id }, () => renderGame());
  });
  $('hint-toggle').addEventListener('click', () => {
    const opening = $('hint-text').hidden;
    $('hint-text').hidden = !opening;
    $('hint-toggle').setAttribute('aria-expanded', String(opening));
    $('hint-toggle').textContent = opening ? '✧ Hide hint' : '✧ Need a little hint?';
  });
  function goHome() { clearError(); changeView('home'); } // the round stays active in the database — Resume is offered
  $('resume-button').addEventListener('click', () => renderGame());
  $('back-home').addEventListener('click', goHome);

  // PR D: Reset my progress — wipe this device's anonymous practice data.
  // Explicit, honest, irrevocable confirmation in child-readable words.
  $('reset-progress').addEventListener('click', () => {
    const msg = 'This will wipe ALL your practice records on this device —\n'
      + 'your scores, your rounds and your history.\n\n'
      + 'This cannot be undone. Wipe everything?';
    if (!window.confirm(msg)) return;
    run('forget', {}, () => {
      // receive() has already applied the fresh (empty) server state.
      $('resume-banner').hidden = true;
      $('reset-note').hidden = false;
      changeView('home');
    });
  });
  $('result-home').addEventListener('click', goHome);
  $('play-again').addEventListener('click', () => run('start', lastChoices, () => renderGame()));

  // The page still has a meaningful home screen if the database is unavailable.
  run('state', undefined, () => state.game ? renderGame() : changeView('home'));
})();
