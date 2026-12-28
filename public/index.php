<?php
declare(strict_types=1);

use App\Http\SessionSecurity;

$appRoot = getenv('MM_APP_ROOT') ?: dirname(__DIR__);
$config = require $appRoot . '/src/bootstrap.php';
SessionSecurity::start($config);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
$csrf = htmlspecialchars($_SESSION['csrf'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="en-GB">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#f7f8fd">
  <meta name="csrf-token" content="<?= $csrf ?>">
  <meta name="description" content="Fun, calm mental maths practice for curious minds. Try ten questions and learn as you go.">
  <title>Mental Maths Lab — A little practice, a lot of progress</title>
  <link rel="stylesheet" href="assets/css/app.css">
  <script src="assets/js/app.js" defer></script>
</head>
<body>
  <div class="app-shell">
    <header class="site-header">
      <a class="brand" href="./" aria-label="Mental Maths Lab home">
        <span class="brand-icon" aria-hidden="true">✳</span>
        <span>Mental Maths <b>Lab</b></span>
      </a>
      <span class="header-pill">✦ Learn at your pace</span>
    </header>

    <main id="main-content">
      <div id="global-error" role="alert" class="alert" hidden></div>

      <section id="view-home" class="home-grid" aria-labelledby="home-title">
        <div class="welcome">
          <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR SPACE TO GROW</div>
          <h1 id="home-title">A little practice.<br><span>A lot of progress.</span></h1>
          <p class="lead">Maths is a skill you build, one question at a time. Ready for a quick brain boost?</p>
          <div class="example-card" aria-label="Example problem">
            <div class="example-top"><span class="mini-label">JUST A TASTE</span><span class="tiny-stars" aria-hidden="true">✦ ✧ ✦</span></div>
            <div class="example-equation">24 <span>+</span> 18 <span>=</span> <span class="example-unknown">?</span></div>
            <div class="example-foot"><span>✧</span> Every number is a new discovery</div>
          </div>
        </div>

        <div id="resume-banner" class="setup-card" hidden style="border-color: var(--brand, #6c5ce7); margin-bottom: 1rem;">
        <p id="resume-text" style="margin: 0 0 .75rem;"></p>
        <button type="button" id="resume-button" class="btn btn-primary">Resume my round →</button>
      </div>

      <div class="setup-card">
          <span class="card-step">01 / GET STARTED</span>
          <h2>Build your brain boost</h2>
          <p class="muted">Ten questions. No pressure. Just progress.</p>
          <form id="setup-form">
            <fieldset class="option-field">
              <legend>What shall we practise?</legend>
              <div class="skill-options">
                <label class="skill-option"><input type="radio" name="skill" value="mixed" checked><span class="skill-emoji" aria-hidden="true">✺</span><span>Mix it up</span></label>
                <label class="skill-option"><input type="radio" name="skill" value="addition"><span class="skill-emoji" aria-hidden="true">+</span><span>Add</span></label>
                <label class="skill-option"><input type="radio" name="skill" value="subtraction"><span class="skill-emoji" aria-hidden="true">−</span><span>Subtract</span></label>
                <label class="skill-option"><input type="radio" name="skill" value="multiplication"><span class="skill-emoji" aria-hidden="true">×</span><span>Multiply</span></label>
                <label class="skill-option"><input type="radio" name="skill" value="division"><span class="skill-emoji" aria-hidden="true">÷</span><span>Divide</span></label>
              </div>
            </fieldset>
            <fieldset class="option-field">
              <legend>Choose your level</legend>
              <div class="level-options">
                <label><input type="radio" name="difficulty" value="starter" checked><span>🌱 Starter</span></label>
                <label><input type="radio" name="difficulty" value="steady"><span>⚡ Steady</span></label>
                <label><input type="radio" name="difficulty" value="stretch"><span>🚀 Stretch</span></label>
              </div>
            </fieldset>
            <button id="start-button" class="button button-primary full" type="submit">Let's go <span aria-hidden="true">→</span></button>
            <p class="form-note">✧ You can stop any time. You are in charge.</p>
          </form>
        </div>

        <div class="setup-card" style="margin-top: 1rem;">
          <span class="card-step">YOUR DATA</span>
          <h2 style="font-size: 1.05rem;">Your practice lives only on this device</h2>
          <p class="muted">We keep your practice records without your name, so they stay private. Want a clean slate? You can wipe them at any time.</p>
          <button type="button" id="reset-progress" class="button button-secondary">Reset my progress</button>
          <p class="form-note" id="reset-note" hidden>✧ All done — your progress has been wiped. You are starting fresh!</p>
        </div>
      </section>

      <section id="view-practice" class="practice-view" hidden aria-labelledby="practice-title">
        <div class="practice-top"><button type="button" class="text-button" id="back-home">← Back to choices</button><span id="practice-mode" class="topic-pill">Mixed · Starter</span></div>
        <div class="practice-card">
          <div class="progress-header"><span id="question-number">Question 1 of 10</span><span id="progress-caption">Take your time</span></div>
          <div class="progress-track" role="progressbar" id="question-progress" aria-label="Practice progress" aria-valuemin="0" aria-valuemax="10" aria-valuenow="0"><div class="progress-fill" id="progress-fill"></div></div>
          <h1 id="practice-title">What do you think?</h1>
          <p class="practice-intro">Use your clever brain. A pencil is welcome too!</p>
          <div id="question-expression" class="question-expression" aria-live="polite">24 + 18 = <span>?</span></div>
          <form id="answer-form" autocomplete="off">
            <label for="answer-input" class="answer-label">Your answer</label>
            <div class="answer-row"><input id="answer-input" name="answer" type="text" inputmode="numeric" pattern="-?[0-9]+" maxlength="7" placeholder="Type a number" required aria-describedby="answer-help"><button type="submit" id="check-button" class="button button-primary">Check answer</button></div>
            <p id="answer-help" class="helper-text">Press Enter to check your answer.</p>
          </form>
          <div class="hint-wrap"><button id="hint-toggle" type="button" class="text-button hint-toggle" aria-expanded="false" aria-controls="hint-text">✧ Need a little hint?</button><p id="hint-text" class="hint-text" hidden></p></div>
          <div id="feedback" class="feedback" aria-live="polite" hidden><strong id="feedback-heading"></strong><p id="feedback-detail"></p></div>
          <button id="next-button" type="button" class="button button-primary next-button" hidden>Next question →</button>
        </div>
      </section>

      <section id="view-results" class="results-view" hidden aria-labelledby="result-title">
        <div class="results-card"><div class="result-sparkle" aria-hidden="true">✦</div><div class="eyebrow centered">MISSION COMPLETE</div><h1 id="result-title">You showed up and tried!</h1><p class="lead result-lead">Every question you attempt makes your maths muscles stronger.</p>
          <div class="score-circle"><strong id="result-score">0<span>/10</span></strong><small>correct answers</small></div>
          <p id="result-message" class="result-message"></p>
          <div class="result-actions"><button id="play-again" type="button" class="button button-primary">Try another round →</button><button id="result-home" type="button" class="button button-secondary">Change choices</button></div>
        </div>
      </section>

      <section class="stats-section" aria-labelledby="stats-title"><div class="stats-heading"><div><span class="eyebrow">YOUR JOURNEY</span><h2 id="stats-title">Small steps add up</h2></div><span class="stats-note">Private to this browser</span></div>
        <div class="stats-grid"><div class="stat"><div class="stat-icon" aria-hidden="true">◎</div><strong id="stat-sessions">—</strong><span>Rounds finished</span></div><div class="stat"><div class="stat-icon" aria-hidden="true">✓</div><strong id="stat-correct">—</strong><span>Answers solved</span></div><div class="stat"><div class="stat-icon" aria-hidden="true">↗</div><strong id="stat-accuracy">—</strong><span>Overall accuracy</span></div></div>
      </section>
    </main>
    <footer class="site-footer"><span>Made for curious minds. No accounts, adverts or leaderboards.</span><span>✦ Keep exploring</span></footer>
  </div>
  <noscript><p class="noscript-message">Please enable JavaScript to play Mental Maths Lab. This app uses no JavaScript frameworks.</p></noscript>
</body>
</html>
