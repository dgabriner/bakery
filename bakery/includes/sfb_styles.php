<?php
/** Shared visual system for the SF Baker sourdough journal. */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}
?>
<style>
  /* SF Baker: a warmer, more tactile layer over the customer portal shell. */
  .sfb-body {
    background:
      radial-gradient(circle at 8% 14%, rgba(225, 183, 101, .14), transparent 24rem),
      linear-gradient(135deg, #fffef8 0%, #f8eee8 100%);
  }
  .sfb-body .portal-top { background: rgba(255, 254, 248, .92); backdrop-filter: blur(14px); }
  .sfb-body .portal-top__name { color: #493124; letter-spacing: .01em; }
  .sfb-app {
    --sfb-espresso: #34221a;
    --sfb-cocoa: #654332;
    --sfb-ochre: #d68855;
    --sfb-cream: #fffaf6;
    --sfb-paper: #f3e6dc;
    --sfb-line: rgba(82, 51, 31, .14);
    max-width: 920px;
    padding-bottom: 28px;
  }
  .sfb-tabs {
    /* Bottom bar — share portal-tabs fixed layout; SFB palette */
    background: var(--sfb-espresso);
    border-top: 1px solid rgba(255, 250, 246, .12);
    box-shadow: 0 -8px 24px rgba(52, 34, 26, .18);
    margin: 0;
    padding: 0;
    padding-bottom: var(--safe-b, env(safe-area-inset-bottom, 0px));
  }
  .sfb-tabs a,
  .sfb-tabs__more {
    appearance: none;
    background: transparent;
    border: 0;
    border-radius: 0;
    color: rgba(255, 250, 246, .72);
    cursor: pointer;
    flex: 1 1 0;
    font: inherit;
    font-size: .68rem;
    font-weight: 650;
    letter-spacing: .01em;
    min-height: var(--nav-h, 64px);
    min-width: 0;
    padding: 6px 4px 8px;
    text-align: center;
    text-decoration: none;
    transform: none;
  }
  .sfb-tabs a:hover,
  .sfb-tabs__more:hover {
    color: #fffaf6;
    transform: none;
  }
  .sfb-tabs a.active,
  .sfb-tabs a[aria-current="page"],
  .sfb-tabs__more.active {
    background: transparent;
    box-shadow: none;
    color: #faede3;
    font-weight: 750;
  }
  .sfb-tabs a svg,
  .sfb-tabs__more svg {
    display: block;
    flex-shrink: 0;
    height: 22px;
    margin: 0 auto 2px;
    opacity: .85;
    width: 22px;
  }
  .sfb-tabs a.active svg,
  .sfb-tabs__more.active svg {
    opacity: 1;
  }
  .portal-sheet__link.is-active {
    background: var(--sand, #faf5f2);
    color: var(--sfb-espresso, #34221a);
    font-weight: 700;
  }
  @media (min-width: 640px) {
    .sfb-tabs {
      border-radius: 16px;
      bottom: 12px;
      left: 50%;
      margin: 0;
      max-width: 640px;
      padding-bottom: 0;
      transform: translateX(-50%);
      width: calc(100% - 24px);
    }
  }
  .sfb-app .card, .sfb-app .delivery-card {
    background: rgba(255, 254, 248, .92);
    border-color: var(--sfb-line);
    border-radius: 18px;
    box-shadow: 0 10px 24px rgba(90, 56, 34, .055);
  }
  .sfb-app .card-header {
    align-items: center;
    background: linear-gradient(90deg, rgba(248, 235, 226, .9), rgba(255, 254, 248, .25));
    border-bottom-color: var(--sfb-line);
    display: flex;
    min-height: 58px;
    padding: 15px 18px;
  }
  .sfb-app .card-header h2, .sfb-app .card h2 {
    color: var(--sfb-espresso);
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 1.08rem;
    letter-spacing: -.01em;
  }
  .sfb-app .card-body { padding: 18px; }
  .sfb-app .add-row { border-top-color: var(--sfb-line); padding: 16px 18px; }
  .sfb-app .section-title {
    color: var(--sfb-espresso);
    font-size: 1.24rem;
    letter-spacing: -.015em;
    margin: 22px 0 12px;
  }
  .sfb-app .btn {
    background: linear-gradient(135deg, #b16a3b, #a53930);
    border-radius: 12px;
    box-shadow: 0 5px 12px rgba(153, 50, 41, .16);
    letter-spacing: .01em;
    transition: box-shadow .18s ease, transform .18s ease;
  }
  .sfb-app .btn:hover { box-shadow: 0 8px 16px rgba(153, 50, 41, .25); transform: translateY(-1px); }
  .sfb-app .btn-secondary {
    background: #fffaf6;
    border-color: rgba(82, 51, 31, .22);
    box-shadow: none;
    color: var(--sfb-espresso);
  }
  .sfb-app .btn-link { color: #b03d33; font-weight: 650; }
  .sfb-app .notice { border-radius: 14px; box-shadow: 0 6px 16px rgba(82, 51, 31, .05); }
  .sfb-app .line-list { margin-bottom: 4px; }
  .sfb-app .line-list li { border-bottom-color: var(--sfb-line); padding: 13px 0; }
  .sfb-app .line-list li:first-child { padding-top: 0; }
  .sfb-app .line-qty, .sfb-app .sfb-grams, .sfb-app .sfb-ratio { color: #b03d33; }
  .sfb-app .badge { font-size: .68rem; letter-spacing: .045em; padding: 5px 9px; text-transform: uppercase; }
  .sfb-app .badge-info { background: #f7e7dd; color: #835232; }
  .sfb-app .badge-ok { background: #def1e7; color: #236140; }
  .sfb-app .badge-muted { background: #f2e5dd; color: #76685d; }
  .sfb-field label > span, .sfb-app .inline-form label > span {
    color: #8f5936;
    font-size: .7rem;
    font-weight: 750;
    letter-spacing: .07em;
    text-transform: uppercase;
  }
  .sfb-tip {
    align-items: center;
    background: #ecd5c5;
    border-radius: 999px;
    color: #70462b;
    cursor: help;
    display: inline-flex !important;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    font-size: .63rem !important;
    font-weight: 800;
    height: 15px;
    justify-content: center;
    letter-spacing: 0 !important;
    line-height: 1;
    margin-left: 4px;
    position: relative;
    text-transform: none !important;
    vertical-align: 1px;
    width: 15px;
  }
  .sfb-tip::after {
    background: var(--sfb-espresso);
    border-radius: 9px;
    bottom: calc(100% + 8px);
    box-shadow: 0 8px 18px rgba(52, 34, 26, .2);
    color: #fffaf6;
    content: attr(data-tooltip);
    font-size: .75rem;
    font-weight: 500;
    left: 0;
    letter-spacing: 0;
    line-height: 1.35;
    opacity: 0;
    padding: 8px 10px;
    pointer-events: none;
    position: absolute;
    text-transform: none;
    transform: translateY(3px);
    transition: opacity .15s ease, transform .15s ease;
    visibility: hidden;
    width: min(220px, 62vw);
    z-index: 10;
  }
  .sfb-tip:hover::after, .sfb-tip:focus-visible::after { opacity: 1; transform: translateY(0); visibility: visible; }
  .sfb-tip:focus-visible { box-shadow: 0 0 0 3px rgba(214, 136, 85, .3); outline: 0; }
  .sfb-field input, .sfb-field select, .sfb-field textarea,
  .sfb-app .inline-form input, .sfb-app .inline-form textarea, .sfb-app .inline-form select,
  .sfb-pct-input {
    background: #fffef8;
    border-color: rgba(82, 51, 31, .18);
    border-radius: 11px;
    color: var(--sfb-espresso);
  }
  .sfb-field input:focus, .sfb-field select:focus, .sfb-field textarea:focus,
  .sfb-app .inline-form input:focus, .sfb-app .inline-form textarea:focus, .sfb-app .inline-form select:focus,
  .sfb-pct-input:focus {
    border-color: var(--sfb-ochre);
    box-shadow: 0 0 0 3px rgba(214, 136, 85, .17);
    outline: 0;
  }
  .sfb-grid2 { display: grid; gap: 12px; grid-template-columns: 1fr 1fr; }
  .sfb-grid3 { display: grid; gap: 12px; grid-template-columns: repeat(3, 1fr); }
  .sfb-pct-input { font-size: 1rem; height: 44px; padding: 6px 10px; text-align: right; width: 90px; }
  .sfb-line-forms, .sfb-feeding__top { align-items: center; display: flex; gap: 8px; }
  .sfb-feeding__top { justify-content: space-between; }

  /* Dashboard */
  .sfb-app .sfb-hero {
    background-color: var(--sfb-espresso);
    background-image:
      linear-gradient(90deg, rgba(33, 20, 12, .92) 0%, rgba(33, 20, 12, .77) 38%, rgba(33, 20, 12, .25) 69%, rgba(33, 20, 12, .08) 100%),
      url('assets/sfb-sourdough-hero.png');
    background-position: center, 69% center;
    background-size: cover;
    border-color: transparent !important;
    box-shadow: 0 16px 30px rgba(52, 34, 26, .22) !important;
    min-height: 268px;
    position: relative;
  }
  .sfb-hero .card-body { display: flex; flex-direction: column; justify-content: center; min-height: 268px; max-width: 500px; position: relative; }
  .sfb-hero .hero-label { color: #f2c5a8; font-size: .7rem; font-weight: 750; letter-spacing: .14em; margin-bottom: 10px; }
  .sfb-hero .sfb-journey-count { color: #fffaf6; font-family: Georgia, 'Times New Roman', serif; font-size: clamp(2.65rem, 9vw, 4.1rem); font-weight: normal; letter-spacing: -.055em; line-height: .95; }
  .sfb-hero .sfb-journey-count span { color: rgba(255, 250, 246, .75) !important; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; font-size: .9rem !important; letter-spacing: 0; }
  .sfb-journey-bar { background: rgba(255, 250, 246, .18); border: 1px solid rgba(255, 250, 246, .24); border-radius: 999px; height: 10px; margin-top: 20px; overflow: hidden; position: relative; }
  .sfb-journey-fill { background: linear-gradient(90deg, #db8e5b, #f1ca7a); border-radius: 999px; box-shadow: 0 0 16px rgba(241, 202, 122, .5); height: 100%; min-width: 0; transition: width .4s ease; }
  .sfb-milestones { display: flex; justify-content: space-between; margin-top: 8px; }
  .sfb-milestones span { color: rgba(255, 250, 246, .5); font-size: .66rem; }
  .sfb-milestones span.hit { color: #f8d6bf; }
  .sfb-hero .muted { color: rgba(255, 250, 246, .78); font-size: .9rem; margin-top: 16px !important; max-width: 310px; }
  .sfb-journey-how { color: rgba(255, 250, 246, .72); font-size: .78rem; line-height: 1.45; margin: 0 0 16px; max-width: 390px; }
  .sfb-hero-action { align-items: center; display: flex; flex-wrap: wrap; gap: 10px 14px; }
  .sfb-hero-action p { color: #fffaf6; display: flex; flex-direction: column; font-size: .82rem; gap: 2px; margin: 0; }
  .sfb-hero-action p span { color: rgba(255, 250, 246, .7); }
  .sfb-hero-action .btn { background: #fffaf6; box-shadow: 0 6px 16px rgba(0, 0, 0, .16); color: var(--sfb-espresso); display: inline-block; padding-left: 20px; padding-right: 20px; width: auto; }
  .sfb-quick { display: grid; gap: 10px; grid-template-columns: repeat(3, 1fr); }
  .sfb-quick a {
    align-items: center;
    background: rgba(255, 254, 248, .8);
    border-color: var(--sfb-line);
    border-radius: 15px;
    box-shadow: 0 6px 14px rgba(82, 51, 31, .045);
    display: flex;
    flex-direction: column;
    font-weight: 600;
    gap: 2px;
    min-height: 92px;
    justify-content: center;
    transition: transform .18s ease, box-shadow .18s ease;
  }
  .sfb-quick a:hover { box-shadow: 0 10px 18px rgba(82, 51, 31, .11); transform: translateY(-2px); }
  .sfb-quick a strong { color: #b03d33; font-family: Georgia, 'Times New Roman', serif; font-size: 1.6rem; line-height: 1; }
  .sfb-app .delivery-card { padding: 17px 18px; transition: box-shadow .18s ease, transform .18s ease; }
  .sfb-app .delivery-card:hover { box-shadow: 0 13px 24px rgba(82, 51, 31, .11); transform: translateY(-2px); }
  .sfb-app .delivery-card-date { color: var(--sfb-espresso); font-size: 1.12rem; }
  .sfb-app .delivery-card-summary { color: #7a6c5f; }
  .sfb-feedback__intro { font-size: .78rem; margin: 4px 0 0; }
  .sfb-feedback .card-header { justify-content: space-between; gap: 12px; }
  .sfb-feedback-list { list-style: none; margin: 0; padding: 0; }
  .sfb-feedback-list li { align-items: center; border-bottom: 1px solid var(--sfb-line); display: flex; gap: 14px; justify-content: space-between; padding: 12px 0; }
  .sfb-feedback-list li:first-child { padding-top: 0; }
  .sfb-feedback-list li:last-child { border-bottom: 0; padding-bottom: 0; }
  .sfb-feedback-list p { color: #654332; font-size: .86rem; line-height: 1.45; margin: 4px 0 0; }
  .sfb-feedback-list .btn-link { flex: 0 0 auto; }
  .sfb-setup__links { display: flex; flex-wrap: wrap; gap: 8px 18px; margin-top: 14px; }

  /* Bake log */
  .sfb-phase { border-left: 4px solid #ebd8ca; }
  .sfb-phase.current { border-left-color: var(--sfb-ochre); box-shadow: 0 12px 28px rgba(179, 102, 50, .1) !important; }
  .sfb-phase > summary { cursor: pointer; justify-content: space-between; list-style: none; }
  .sfb-phase > summary::-webkit-details-marker { display: none; }
  .sfb-phase > summary::after { color: #a53930; content: '+'; font-size: 1.2rem; font-weight: 700; margin-left: auto; padding-left: 10px; }
  .sfb-phase[open] > summary::after { content: '−'; }
  .sfb-phase:not([open]) > summary { border-bottom: 0; }
  .sfb-phase > summary h2 { margin: 0; }
  .sfb-timeline { display: flex; gap: 5px; margin-bottom: 16px; }
  .sfb-timeline span { background: #f0e2d9; border-radius: 9px; color: #7f7064; font-size: .67rem; padding: 8px 3px; }
  .sfb-timeline span.hit { background: #dcf0e6; color: #2e6a4a; }
  .sfb-timeline span.now { background: linear-gradient(135deg, #b0693b, #9b362d); box-shadow: 0 4px 10px rgba(155, 54, 45, .18); }
  .sfb-photos { display: grid; gap: 10px; grid-template-columns: repeat(3, 1fr); margin-top: 10px; }
  .sfb-photo { aspect-ratio: 1; border-color: var(--sfb-line); border-radius: 12px; box-shadow: 0 3px 9px rgba(52, 34, 26, .08); display: block; object-fit: cover; width: 100%; }
  .sfb-photo-wrap { position: relative; }
  .sfb-photo-wrap form { position: absolute; right: 4px; top: 4px; }
  .sfb-photo-del { background: rgba(0, 0, 0, .55); border: 0; border-radius: 999px; color: #fff; cursor: pointer; font-size: .8rem; height: 28px; width: 28px; }
  .sfb-caption { color: var(--muted); font-size: .72rem; margin-top: 3px; }
  .sfb-turn { border-bottom-color: var(--sfb-line); padding: 12px 0; }
  .sfb-feeding { border-bottom-color: var(--sfb-line); padding: 13px 0; }

  /* Batch discussion */
  .sfb-discussion__intro { margin: 4px 0 0; }
  .sfb-message-list { display: grid; gap: 10px; }
  .sfb-message {
    background: #fffaf6;
    border: 1px solid var(--sfb-line);
    border-radius: 13px;
    padding: 12px;
  }
  .sfb-message--admin { background: #eef8f2; border-color: #c4e6d3; }
  .sfb-message--reply { margin-left: 18px; }
  .sfb-message__meta { align-items: center; display: flex; flex-wrap: wrap; gap: 5px 7px; }
  .sfb-message__meta strong { color: var(--sfb-espresso); font-size: .84rem; }
  .sfb-message__role, .sfb-message__meta time { color: #7a6c5f; font-size: .72rem; }
  .sfb-message__type {
    background: #f7e7dd;
    border-radius: 999px;
    color: #835232;
    font-size: .65rem;
    font-weight: 750;
    letter-spacing: .04em;
    padding: 3px 7px;
    text-transform: uppercase;
  }
  .sfb-message__type.is-resolved { background: #d9efe3; color: #236140; }
  .sfb-message__body { color: var(--sfb-espresso); font-size: .9rem; line-height: 1.48; margin: 8px 0 0; }
  .sfb-discussion__composer { border-top: 1px solid var(--sfb-line); margin-top: 18px; padding-top: 16px; }

  /* Resources and community: a public-facing view intentionally separate from the private bake log. */
  .sfb-resource-hero, .sfb-community-hero, .sfb-shared-batch-hero {
    background: linear-gradient(135deg, #493124, #7d4f2f);
    border-color: transparent !important;
    color: #fffaf6;
  }
  .sfb-resource-hero h2, .sfb-community-hero h2, .sfb-shared-batch-hero h2 { color: #fffaf6 !important; font-size: clamp(1.65rem, 5vw, 2.35rem) !important; }
  .sfb-resource-hero .hero-label, .sfb-community-hero .hero-label, .sfb-shared-batch-hero .hero-label { color: #f2c5a8; }
  .sfb-resource-hero .muted, .sfb-community-hero .muted, .sfb-shared-batch-hero .muted { color: rgba(255, 250, 246, .76); }
  .sfb-resource-grid { display: grid; gap: 14px; margin-top: 14px; }
  .sfb-resource-card h2 { margin-top: 0; }
  .sfb-resource-card__lead { color: #70472b; font-weight: 650; line-height: 1.45; }
  .sfb-resource-card__circle {
    color: #835232;
    font-size: .68rem;
    font-weight: 750;
    letter-spacing: .06em;
    margin: 0 0 6px;
    text-transform: uppercase;
  }
  .sfb-resource-card__next {
    background: #f9efe9;
    border-left: 4px solid #c8885e;
    border-radius: 0 10px 10px 0;
    color: #493124;
    line-height: 1.45;
    margin: 12px 0 0;
    padding: 8px 10px;
  }
  .sfb-resource-card--trouble { border-color: #e3c2ad; }
  .sfb-resource-card ul { color: #654332; line-height: 1.52; margin: 12px 0 0; padding-left: 1.2rem; }
  .sfb-resource-card li + li { margin-top: 8px; }
  .sfb-resource-sources { margin-top: 14px; }
  .sfb-resource-sources a { color: #a53930; font-weight: 650; }
  .sfb-resource-action { margin-top: 14px; }
  .sfb-app .section-title { margin: 22px 0 8px; }

  .sfb-disclosure, .sfb-community-disclosure {
    background: rgba(255, 250, 246, .12);
    border: 1px solid rgba(255, 250, 246, .28);
    border-radius: 12px;
    color: #fffaf6;
    font-size: .88rem;
    line-height: 1.45;
    margin: 14px 0 0;
    padding: 10px 12px;
  }
  .sfb-library-strip { margin-top: 4px; }
  .sfb-library-strip .hero-label { margin: 0 0 10px; }
  .sfb-library-strip__list { display: grid; gap: 8px; list-style: none; margin: 0; padding: 0; }
  .sfb-library-strip__list > li > a:not(.sfb-library-strip__ask) {
    background: #faf0ea;
    border-radius: 12px;
    color: var(--sfb-espresso);
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 10px 12px;
    text-decoration: none;
  }
  .sfb-library-strip__list > li > a:not(.sfb-library-strip__ask):hover { background: #f5e5da; }
  .sfb-library-strip__list span { color: #7a6c5f; font-size: .78rem; line-height: 1.4; }
  .sfb-library-strip__ask {
    background: transparent;
    color: var(--sfb-espresso);
    display: inline-block;
    font-size: .78rem;
    font-weight: 700;
    margin: 4px 0 0 4px;
    padding: 0;
    text-decoration: underline;
  }
  .sfb-human-loaves { color: #fffaf6; font-weight: 650; margin: 12px 0 0; }
  .sfb-process-hint { color: #7a6c5f; font-size: .82rem; line-height: 1.4; margin: 8px 0 0; }
  .sfb-process-hint.is-warn { color: #a53930; font-weight: 650; }
  .sfb-resource-card .btn-row { margin-top: 14px; }
  .sfb-library-panel .hero-label { margin: 0 0 6px; }
  .sfb-review-list { margin: 10px 0 0; padding-left: 1.2rem; }
  .sfb-review-list li { margin: 0 0 8px; }
  .sfb-review-list a { color: var(--sfb-espresso); font-weight: 650; }
  .sfb-diagnose-chips { display: flex; flex-wrap: wrap; gap: 8px; list-style: none; margin: 10px 0 0; padding: 0; }
  .sfb-diagnose-chips li {
    align-items: center;
    background: #faf0ea;
    border-radius: 999px;
    display: inline-flex;
    gap: 8px;
    padding: 6px 10px 6px 12px;
  }
  .sfb-diagnose-chips a { color: var(--sfb-espresso); font-size: .8rem; font-weight: 650; text-decoration: none; }
  .sfb-diagnose-chips .btn-link { font-size: .72rem; }
  .sfb-library-panel__suggest { color: #835232; font-size: .72rem; font-weight: 750; letter-spacing: .04em; margin: 10px 0 0; text-transform: uppercase; }

  .sfb-community-compose { margin-top: 14px; }
  .sfb-community-filters { display: flex; flex-wrap: wrap; gap: 7px; margin: 18px 0; }
  .sfb-community-filters a {
    background: rgba(255, 254, 248, .8);
    border: 1px solid var(--sfb-line);
    border-radius: 999px;
    color: #7d4f2f;
    font-size: .76rem;
    font-weight: 700;
    padding: 7px 10px;
    text-decoration: none;
  }
  .sfb-community-filters a.active { background: #7d4f2f; border-color: #7d4f2f; color: #fffaf6; }
  .sfb-community-feed, .sfb-community-replies { display: grid; gap: 12px; }
  .sfb-topic-card h3 { font-family: Georgia, 'Times New Roman', serif; font-size: 1.15rem; line-height: 1.22; margin: 8px 0; }
  .sfb-topic-card h3 a { color: var(--sfb-espresso); text-decoration: none; }
  .sfb-topic-card h3 a:hover { color: #b03d33; text-decoration: underline; }
  .sfb-topic-card p, .sfb-community-reply p, .sfb-topic-detail__body { color: #5e3e2f; line-height: 1.55; }
  .sfb-topic-card__meta { align-items: center; color: #7a6c5f; display: flex; flex-wrap: wrap; font-size: .74rem; gap: 5px 8px; }
  .sfb-topic-card__category {
    background: #f7e7dd;
    border-radius: 999px;
    color: #835232;
    font-size: .65rem;
    font-weight: 750;
    letter-spacing: .04em;
    padding: 3px 7px;
    text-transform: uppercase;
  }
  .sfb-topic-card__batch {
    background: #f9efe9;
    border: 1px solid #e9d1c2;
    border-radius: 12px;
    color: var(--sfb-espresso);
    display: flex;
    flex-direction: column;
    gap: 2px;
    margin: 13px 0;
    padding: 10px 12px;
    text-decoration: none;
  }
  .sfb-topic-card__batch:hover { border-color: #c8885e; box-shadow: 0 4px 10px rgba(82, 51, 31, .08); }
  .sfb-topic-card__batch span, .sfb-topic-card__batch small { color: #7a6c5f; font-size: .71rem; }
  .sfb-topic-detail h2 { font-size: clamp(1.4rem, 5vw, 2rem) !important; margin: 12px 0; }
  .sfb-topic-detail__body { font-size: 1rem; }
  .sfb-back-link { margin: 0 0 12px; }
  .sfb-back-link a { color: #a53930; font-size: .84rem; font-weight: 700; }

  .sfb-batch-share { border-left: 4px solid #d68855; }
  .sfb-batch-share h2 { margin: 0 0 6px; }
  .sfb-batch-share__revoke { margin: 12px 0 0; text-align: center; }
  .sfb-batch-share__revoke .btn-link { background: transparent; border: 0; cursor: pointer; font: inherit; }
  .sfb-shared-batch-hero__formula { font-family: Georgia, 'Times New Roman', serif; font-size: 1.05rem; margin: 4px 0 14px; }
  .sfb-shared-facts { display: grid; gap: 10px; grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 0; }
  .sfb-shared-facts div { background: #faf0ea; border-radius: 11px; padding: 10px; }
  .sfb-shared-facts dt { color: #7a6c5f; font-size: .68rem; font-weight: 750; letter-spacing: .06em; text-transform: uppercase; }
  .sfb-shared-facts dd { color: var(--sfb-espresso); font-weight: 700; margin: 4px 0 0; }
  .sfb-shared-photos { display: grid; gap: 11px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .sfb-shared-photos figure { margin: 0; }
  .sfb-shared-photos img { aspect-ratio: 1; border-radius: 12px; box-shadow: 0 4px 12px rgba(52, 34, 26, .1); display: block; object-fit: cover; width: 100%; }
  .sfb-shared-photos figcaption { color: #7a6c5f; font-size: .74rem; margin-top: 5px; }

  .sfb-origin-badge {
    border-radius: 999px;
    display: inline-block;
    font-size: .68rem;
    font-weight: 650;
    letter-spacing: .02em;
    line-height: 1.2;
    padding: .18rem .55rem;
    vertical-align: middle;
  }
  .sfb-origin-badge--human {
    background: #e4f4eb;
    color: #215c3c;
  }
  .sfb-origin-badge--synthetic {
    background: #f3e7de;
    color: #654332;
  }
  .sfb-origin-badge--coach {
    background: #e6eef6;
    color: #1c3f5c;
  }

  .visually-hidden {
    border: 0;
    clip: rect(0 0 0 0);
    height: 1px;
    margin: -1px;
    overflow: hidden;
    padding: 0;
    position: absolute;
    width: 1px;
  }
  .sfb-community-disclosure {
    color: rgba(255, 250, 246, .88);
    font-size: .9rem;
    margin: 10px 0 0;
  }
  .sfb-community-search {
    align-items: stretch;
    display: flex;
    gap: 8px;
    margin: 16px 0 0;
  }
  .sfb-community-search label { flex: 1; margin: 0; }
  .sfb-community-search input[type="search"] {
    border: 1px solid var(--sfb-line);
    border-radius: 12px;
    font: inherit;
    padding: 10px 12px;
    width: 100%;
  }
  .sfb-activity { margin-top: 14px; }
  .sfb-activity-list { display: grid; gap: 8px; list-style: none; margin: 0; padding: 0; }
  .sfb-activity-list a {
    align-items: baseline;
    background: #faf0ea;
    border-radius: 12px;
    color: inherit;
    display: grid;
    gap: 2px;
    padding: 10px 12px;
    text-decoration: none;
  }
  .sfb-activity-list a:hover { background: #f5e5da; }
  .sfb-activity-list__kind {
    color: #835232;
    font-size: .65rem;
    font-weight: 750;
    letter-spacing: .04em;
    text-transform: uppercase;
  }
  .sfb-activity-list__meta {
    align-items: center;
    color: #7a6c5f;
    display: flex;
    flex-wrap: wrap;
    font-size: .74rem;
    gap: 6px;
  }
  .sfb-topic-card--pinned { border-color: #c8885e; }
  .sfb-topic-card__pinned {
    background: #f5d5c0;
    border-radius: 999px;
    color: #6f3a17;
    font-size: .65rem;
    font-weight: 750;
    letter-spacing: .04em;
    padding: 3px 7px;
    text-transform: uppercase;
  }
  .sfb-community-compose--coach { border-left: 4px solid #1c3f5c; }
  .sfb-community-reply--coach { border-left: 4px solid #1c3f5c; }
  .sfb-hero-actions { margin: 14px 0 0; }
  .sfb-filter-note { color: #7a6c5f; font-size: .82rem; margin: 0 0 12px; }
  .sfb-filter-note a { color: #a53930; font-weight: 700; }
  details.sfb-community-compose { margin-top: 18px; }
  details.sfb-community-compose > summary {
    cursor: pointer;
    list-style: none;
  }
  details.sfb-community-compose > summary::-webkit-details-marker { display: none; }
  details.sfb-community-compose > summary h2 { margin: 0; }
  .sfb-inline-bake {
    background: #f9efe9;
    border: 1px solid #e9d1c2;
    border-radius: 14px;
    margin: 16px 0 0;
    padding: 14px;
  }
  .sfb-inline-bake__label {
    color: #835232;
    font-size: .65rem;
    font-weight: 750;
    letter-spacing: .04em;
    margin: 0 0 4px;
    text-transform: uppercase;
  }
  .sfb-inline-bake h3 { font-family: Georgia, 'Times New Roman', serif; font-size: 1.1rem; margin: 0 0 6px; }
  .sfb-inline-bake__baker { align-items: center; display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 10px; }
  .sfb-inline-bake__facts { display: flex; flex-wrap: wrap; gap: 6px; list-style: none; margin: 0 0 12px; padding: 0; }
  .sfb-inline-bake__facts li {
    background: #fffef8;
    border-radius: 999px;
    font-size: .74rem;
    font-weight: 650;
    padding: 4px 8px;
  }
  .sfb-inline-bake__photos { display: grid; gap: 8px; grid-template-columns: repeat(3, minmax(0, 1fr)); margin: 0 0 12px; }
  .sfb-inline-bake__photos img { aspect-ratio: 1; border-radius: 10px; display: block; object-fit: cover; width: 100%; }
  .sfb-lane-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
  .sfb-lane-actions .btn { width: auto; }
  .sfb-lane-split { margin: 12px 0 0; text-align: center; }
  .sfb-lane-split a { color: #a53930; font-weight: 700; }
  .sfb-bake-discussions { display: grid; gap: 8px; list-style: none; margin: 0; padding: 0; }
  .sfb-bake-discussions a {
    background: #faf0ea;
    border-radius: 12px;
    color: inherit;
    display: grid;
    gap: 2px;
    padding: 10px 12px;
    text-decoration: none;
  }
  .sfb-bake-discussions a:hover { background: #f5e5da; }
  .sfb-bake-discussions span { color: #7a6c5f; font-size: .78rem; }
  .sfb-bake-log { display: grid; gap: 8px; list-style: none; margin: 0; padding: 0; }
  .sfb-bake-log li {
    align-items: baseline;
    background: #faf0ea;
    border-radius: 11px;
    display: flex;
    flex-wrap: wrap;
    gap: 8px 12px;
    justify-content: space-between;
    padding: 10px 12px;
  }

  @media (min-width: 640px) {
    .sfb-app { padding-top: 24px; }
    .sfb-hero { min-height: 304px; }
    .sfb-hero .card-body { min-height: 304px; padding: 30px; }
    .sfb-app .card-body { padding: 20px; }
    .sfb-app .card-header, .sfb-app .add-row { padding-left: 20px; padding-right: 20px; }
    .sfb-resource-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sfb-shared-photos { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  }
  @media (max-width: 639px) {
    .sfb-grid2, .sfb-grid3, .sfb-app .inline-form { grid-template-columns: 1fr !important; }
  }
  @media (max-width: 430px) {
    .sfb-hero { background-position: center, 62% center; }
    .sfb-hero .card-body { min-height: 250px; }
    .sfb-feedback .card-header, .sfb-feedback-list li { align-items: flex-start; flex-direction: column; }
    .sfb-quick a { min-height: 76px; }
  }
</style>
