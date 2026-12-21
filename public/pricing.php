<?php
/**
 * ReachSkyline — Standalone SaaS Pricing & Plans Page
 * URL: http://127.0.0.1:8080/pricing.php (Local) | https://reachskyline.com/chat-session/pricing.php (Live)
 */

require_once __DIR__ . '/wa-config.php';
require_once __DIR__ . '/wa-usage.php';

$brandCfg = getBrandSettings();
$brandLogoUrl = getBrandLogoUrlPath();
$appName = $brandCfg['app_name'] ?: 'ReachSkyline';
$bizName = $brandCfg['business_name'] ?: 'Reach Skyline';
$waPhone = defined('WA_PHONE_DISPLAY') ? WA_PHONE_DISPLAY : '917904449342';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/png" href="<?= htmlspecialchars($brandLogoUrl) ?>" />
  <title>Pricing &amp; Plans — <?= htmlspecialchars($appName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <style>
    :root {
      --bg: #f8fafc;
      --surface: #ffffff;
      --surface-2: #f1f5f9;
      --border: #e2e8f0;
      --border-strong: #cbd5e1;
      --text: #0f172a;
      --muted: #475569;
      --muted-light: #94a3b8;
      --primary: #059669;
      --primary-hover: #047857;
      --primary-dark: #064e3b;
      --primary-soft: #ecfdf5;
      --primary-border: #a7f3d0;
      --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.05);
      --shadow-card: 0 10px 28px -10px rgba(15, 23, 42, 0.07);
      --shadow-pop: 0 20px 44px -12px rgba(5, 150, 105, 0.18);
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
      -webkit-font-smoothing: antialiased;
    }
    a { text-decoration: none; color: inherit; }
    button { font-family: inherit; }

    /* Top Navigation */
    .topbar {
      position: sticky;
      top: 0;
      z-index: 50;
      background: rgba(255, 255, 255, 0.92);
      backdrop-filter: blur(12px);
      border-bottom: 1px solid var(--border);
    }
    .topbar-inner {
      max-width: 1280px;
      margin: 0 auto;
      padding: 14px 28px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
    }
    .brand-link {
      display: inline-flex;
      align-items: center;
      gap: 10px;
    }
    .brand-logo-pill {
      width: 36px;
      height: 36px;
      border-radius: 10px;
      background: #0f172a;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }
    .brand-logo-pill img {
      width: 22px;
      height: 22px;
      object-fit: contain;
    }
    .brand-name {
      font-size: 16px;
      font-weight: 800;
      letter-spacing: -0.02em;
      color: var(--text);
    }
    .brand-tag {
      font-size: 11px;
      font-weight: 600;
      color: var(--primary-dark);
      background: var(--primary-soft);
      border: 1px solid var(--primary-border);
      padding: 3px 10px;
      border-radius: 999px;
      margin-left: 4px;
    }
    .nav-actions {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      padding: 9px 16px;
      border-radius: 10px;
      font-size: 13.5px;
      font-weight: 600;
      cursor: pointer;
      transition: all 0.16s ease;
      border: 1px solid transparent;
      white-space: nowrap;
    }
    .btn-outline {
      background: var(--surface);
      border-color: var(--border-strong);
      color: var(--text);
    }
    .btn-outline:hover {
      border-color: var(--primary);
      color: var(--primary);
      background: var(--primary-soft);
    }
    .btn-primary {
      background: var(--primary);
      color: #ffffff;
    }
    .btn-primary:hover {
      background: var(--primary-hover);
    }
    .btn-dark {
      background: #0f172a;
      color: #ffffff;
    }
    .btn-dark:hover {
      background: #1e293b;
    }

    /* Hero Section */
    .hero {
      background: linear-gradient(180deg, #ecfdf5 0%, #f8fafc 100%);
      padding: 56px 24px 40px;
      text-align: center;
    }
    .hero-inner {
      max-width: 780px;
      margin: 0 auto;
    }
    .eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      background: #ffffff;
      border: 1px solid var(--primary-border);
      color: var(--primary-dark);
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 600;
      margin-bottom: 18px;
      box-shadow: var(--shadow-sm);
    }
    .eyebrow-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: var(--primary);
      flex-shrink: 0;
    }
    .hero h1 {
      font-size: clamp(28px, 4vw, 42px);
      font-weight: 800;
      letter-spacing: -0.03em;
      line-height: 1.16;
      color: var(--text);
      margin-bottom: 14px;
    }
    .hero h1 span {
      color: var(--primary);
    }
    .hero p {
      font-size: 15.5px;
      color: var(--muted);
      max-width: 640px;
      margin: 0 auto 26px;
      line-height: 1.6;
    }

    /* Billing & Currency Controls */
    .controls-bar {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
      flex-wrap: wrap;
    }
    .toggle-pill {
      display: inline-flex;
      align-items: center;
      background: #ffffff;
      border: 1px solid var(--border-strong);
      padding: 4px;
      border-radius: 11px;
      box-shadow: var(--shadow-sm);
    }
    .toggle-btn {
      border: none;
      background: transparent;
      padding: 7px 14px;
      border-radius: 8px;
      font-size: 13px;
      font-weight: 600;
      color: var(--muted);
      cursor: pointer;
      transition: all 0.15s ease;
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }
    .toggle-btn.active {
      background: #0f172a;
      color: #ffffff;
    }
    .save-tag {
      background: #dcfce7;
      color: #15803d;
      font-size: 10.5px;
      font-weight: 700;
      padding: 2px 7px;
      border-radius: 999px;
    }
    .toggle-btn.active .save-tag {
      background: var(--primary);
      color: #ffffff;
    }

    /* Main Container */
    .container {
      max-width: 1280px;
      margin: 0 auto;
      padding: 0 28px;
    }

    /* 4-Column Strictly Aligned Pricing Grid */
    .pricing-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 20px;
      align-items: stretch;
      margin-top: 8px;
    }
    .plan-card {
      position: relative;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 26px 22px 24px;
      display: flex;
      flex-direction: column;
      box-shadow: var(--shadow-card);
      transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
    }
    .plan-card:hover {
      transform: translateY(-2px);
      border-color: var(--border-strong);
    }
    .plan-card.popular {
      border: 2px solid var(--primary);
      padding: 25px 21px 23px; /* Compensate 2px border so inner content baselines match 1px cards */
      box-shadow: var(--shadow-pop);
      background: linear-gradient(180deg, #f0fdf4 0%, #ffffff 135px);
    }
    .popular-ribbon {
      position: absolute;
      top: -13px;
      left: 50%;
      transform: translateX(-50%);
      background: var(--primary);
      color: #ffffff;
      font-size: 10.5px;
      font-weight: 700;
      letter-spacing: 0.05em;
      text-transform: uppercase;
      padding: 4px 14px;
      border-radius: 999px;
      white-space: nowrap;
      box-shadow: 0 4px 10px rgba(5, 150, 105, 0.25);
    }

    /* Fixed-Height Top Zones so All 4 Cards Align Horizontally */
    .plan-head {
      height: 82px;
      display: flex;
      flex-direction: column;
      justify-content: flex-start;
    }
    .plan-tier-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      height: 26px;
    }
    .plan-tier-name {
      font-size: 19px;
      font-weight: 800;
      letter-spacing: -0.02em;
      color: var(--text);
    }
    .plan-badge {
      font-size: 11px;
      font-weight: 700;
      padding: 3px 9px;
      border-radius: 999px;
      white-space: nowrap;
    }
    .plan-persona {
      font-size: 12.5px;
      color: var(--muted);
      margin-top: 8px;
      line-height: 1.45;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }

    .price-box {
      height: 82px;
      margin: 12px 0 16px;
      padding-bottom: 14px;
      border-bottom: 1px solid var(--border);
      display: flex;
      flex-direction: column;
      justify-content: center;
    }
    .price-row {
      display: flex;
      align-items: baseline;
      gap: 3px;
    }
    .price-currency {
      font-size: 20px;
      font-weight: 700;
      color: var(--text);
    }
    .price-amount {
      font-size: 36px;
      font-weight: 800;
      letter-spacing: -0.03em;
      color: var(--text);
      line-height: 1;
    }
    .price-period {
      font-size: 13px;
      color: var(--muted);
      font-weight: 500;
      margin-left: 2px;
    }
    .price-note {
      font-size: 11.5px;
      color: var(--muted-light);
      margin-top: 6px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    /* Uniform 2x2 Quota Summary Grid */
    .quota-box {
      background: var(--bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 11px 12px;
      margin-bottom: 16px;
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px 8px;
      height: 102px;
      align-content: center;
    }
    .plan-card.popular .quota-box {
      background: #ffffff;
      border-color: var(--primary-border);
    }
    .quota-item {
      display: flex;
      flex-direction: column;
      gap: 2px;
      min-width: 0;
    }
    .quota-lbl {
      font-size: 10px;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--muted);
      font-weight: 700;
      white-space: nowrap;
    }
    .quota-val {
      font-size: 12.5px;
      font-weight: 800;
      color: var(--text);
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .plan-cta {
      width: 100%;
      height: 42px;
      padding: 0 14px;
      margin-bottom: 20px;
      border-radius: 10px;
      font-size: 13.5px;
      flex-shrink: 0;
    }

    .feat-group-title {
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--muted);
      margin-bottom: 12px;
      height: 16px;
    }
    .feat-list {
      list-style: none;
      display: flex;
      flex-direction: column;
      gap: 10px;
      flex: 1;
    }
    .feat-list li {
      display: grid;
      grid-template-columns: 18px minmax(0, 1fr);
      column-gap: 10px;
      align-items: start;
      font-size: 13px;
      color: #1e293b;
      line-height: 1.42;
    }
    .feat-list li.disabled {
      color: var(--muted-light);
    }
    .feat-text {
      display: block;
      min-width: 0;
      word-break: normal;
    }
    .feat-text strong {
      font-weight: 600;
      color: var(--text);
    }
    .feat-text code {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 11.5px;
      background: var(--surface-2);
      padding: 1px 5px;
      border-radius: 4px;
      color: #0f172a;
    }
    .feat-icon {
      width: 18px;
      height: 18px;
      border-radius: 50%;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 10.5px;
      font-weight: 800;
      margin-top: 1px;
    }
    .feat-icon.yes {
      background: #dcfce7;
      color: #059669;
    }
    .feat-icon.no {
      background: #f1f5f9;
      color: #94a3b8;
    }

    /* Zero Markup Banner */
    .zero-markup-card {
      margin: 40px auto 0;
      background: linear-gradient(135deg, #064e3b 0%, #0f172a 100%);
      color: #ffffff;
      border-radius: 18px;
      padding: 28px 32px;
      display: grid;
      grid-template-columns: 1.25fr 1fr;
      gap: 28px;
      align-items: center;
      box-shadow: var(--shadow-card);
    }
    .zero-markup-card h3 {
      font-size: 19px;
      font-weight: 800;
      margin-bottom: 8px;
      letter-spacing: -0.01em;
    }
    .zero-markup-card p {
      font-size: 13.5px;
      color: #cbd5e1;
      line-height: 1.6;
    }
    .meta-rates-grid {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 12px;
    }
    .meta-rate-pill {
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.16);
      border-radius: 12px;
      padding: 14px 10px;
      text-align: center;
      display: flex;
      flex-direction: column;
      justify-content: center;
      gap: 4px;
    }
    .meta-rate-pill strong {
      display: block;
      font-size: 18px;
      font-weight: 800;
      color: #6ee7b7;
      line-height: 1.1;
    }
    .meta-rate-pill span {
      font-size: 11.5px;
      color: #e2e8f0;
      line-height: 1.35;
    }

    /* Full Comparison Table */
    .section-block {
      padding: 64px 0 12px;
    }
    .section-head {
      text-align: center;
      max-width: 640px;
      margin: 0 auto 28px;
    }
    .section-head h2 {
      font-size: 27px;
      font-weight: 800;
      letter-spacing: -0.02em;
      margin-bottom: 6px;
    }
    .section-head p {
      font-size: 14.5px;
      color: var(--muted);
    }
    .table-wrap {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 18px;
      overflow-x: auto;
      box-shadow: var(--shadow-card);
    }
    table.comp-table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
      min-width: 820px;
    }
    .comp-table col.col-feat { width: 36%; }
    .comp-table col.col-tier { width: 16%; }
    .comp-table th,
    .comp-table td {
      padding: 13px 16px;
      text-align: center;
      vertical-align: middle;
      border-bottom: 1px solid var(--border);
      font-size: 13px;
      color: #334155;
    }
    .comp-table tbody tr:last-child td {
      border-bottom: none;
    }
    .comp-table th:first-child,
    .comp-table td:first-child {
      text-align: left;
      font-weight: 600;
      color: var(--text);
      padding-left: 22px;
    }
    .comp-table thead th {
      background: #f8fafc;
      font-size: 14px;
      font-weight: 800;
      color: var(--text);
      padding: 16px;
    }
    .comp-table thead th.col-pop {
      background: #ecfdf5;
      color: var(--primary-dark);
    }
    .comp-table td.col-pop {
      background: rgba(236, 253, 245, 0.45);
    }
    .comp-table tr.cat-row td {
      background: var(--surface-2);
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--primary-dark);
      padding: 10px 22px;
      text-align: left;
    }
    .comp-table td code {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 11.5px;
      background: var(--surface-2);
      padding: 2px 6px;
      border-radius: 4px;
    }
    .chk-yes {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 20px;
      height: 20px;
      border-radius: 50%;
      background: #dcfce7;
      color: var(--primary);
      font-weight: 800;
      font-size: 11.5px;
    }
    .chk-no {
      color: #cbd5e1;
      font-weight: 600;
    }

    /* FAQ Section */
    .faq-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 18px;
      margin-bottom: 64px;
    }
    .faq-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 22px 24px;
      box-shadow: var(--shadow-sm);
    }
    .faq-card h4 {
      font-size: 14.5px;
      font-weight: 700;
      margin-bottom: 8px;
      color: var(--text);
    }
    .faq-card p {
      font-size: 13px;
      color: var(--muted);
      line-height: 1.62;
    }

    .footer {
      border-top: 1px solid var(--border);
      background: #ffffff;
      padding: 24px;
      text-align: center;
      font-size: 12.5px;
      color: var(--muted);
    }

    @media (max-width: 1140px) {
      .pricing-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px;
      }
      .zero-markup-card {
        grid-template-columns: 1fr;
      }
    }
    @media (max-width: 640px) {
      .topbar-inner { padding: 12px 16px; }
      .brand-tag { display: none; }
      .hero { padding: 40px 16px 28px; }
      .container { padding: 0 16px; }
      .pricing-grid {
        grid-template-columns: 1fr;
        gap: 24px;
      }
      .plan-head, .price-box, .quota-box, .feat-group-title {
        height: auto;
      }
      .meta-rates-grid {
        grid-template-columns: 1fr;
      }
      .zero-markup-card {
        padding: 22px 18px;
      }
      .faq-grid {
        grid-template-columns: 1fr;
      }
    }
  </style>
</head>
<body>

  <!-- Top Navigation -->
  <header class="topbar">
    <div class="topbar-inner">
      <a href="pricing.php" class="brand-link">
        <span class="brand-logo-pill">
          <img src="<?= htmlspecialchars($brandLogoUrl) ?>" alt="<?= htmlspecialchars($appName) ?>" />
        </span>
        <span class="brand-name"><?= htmlspecialchars($appName) ?></span>
        <span class="brand-tag">WhatsApp Booking &amp; Chatbot SaaS</span>
      </a>
      <div class="nav-actions">
        <a href="wa-inbox.php" class="btn btn-outline">Studio Dashboard</a>
        <a href="https://wa.me/<?= htmlspecialchars($waPhone) ?>?text=Hi%2C%20I%20want%20to%20book%20a%20live%20demo%20of%20<?= rawurlencode($appName) ?>" target="_blank" class="btn btn-primary">Book Live Demo</a>
      </div>
    </div>
  </header>

  <!-- Hero -->
  <section class="hero">
    <div class="hero-inner">
      <div class="eyebrow">
        <span class="eyebrow-dot"></span>
        Official Meta Cloud API • 0% Message Markup • In-Chat Google Meet Booking
      </div>
      <h1>Simple, Transparent <span>SaaS Pricing</span> That Scales With Your Leads</h1>
      <p>
        Convert WhatsApp conversations into qualified leads and confirmed Google Calendar &amp; Google Meet calls right inside chat — zero landing page drop-offs.
      </p>

      <div class="controls-bar">
        <div class="toggle-pill" role="group" aria-label="Billing period">
          <button type="button" class="toggle-btn" id="btnMonthly" onclick="setBilling('monthly')">Monthly</button>
          <button type="button" class="toggle-btn active" id="btnYearly" onclick="setBilling('yearly')">
            Yearly <span class="save-tag">Save 20%</span>
          </button>
        </div>

        <div class="toggle-pill" role="group" aria-label="Currency">
          <button type="button" class="toggle-btn active" id="btnInr" onclick="setCurrency('INR')">INR (₹)</button>
          <button type="button" class="toggle-btn" id="btnUsd" onclick="setCurrency('USD')">USD ($)</button>
        </div>
      </div>
    </div>
  </section>

  <!-- 4-Tier Pricing Cards -->
  <main class="container">
    <div class="pricing-grid">

      <!-- TIER 1: FREE -->
      <div class="plan-card">
        <div class="plan-head">
          <div class="plan-tier-row">
            <span class="plan-tier-name">Free</span>
            <span class="plan-badge" style="background:#f1f5f9;color:#475569;">Sandbox / Trial</span>
          </div>
          <p class="plan-persona">Test your first automated WhatsApp enquiry bot with live chat inbox.</p>
        </div>

        <div class="price-box">
          <div class="price-row">
            <span class="price-currency" data-curr>₹</span>
            <span class="price-amount" data-plan="free">0</span>
            <span class="price-period">/ forever</span>
          </div>
          <div class="price-note" data-note="free">No credit card required</div>
        </div>

        <div class="quota-box">
          <div class="quota-item">
            <span class="quota-lbl">Chatbot Flows</span>
            <span class="quota-val">1 Flow</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Bot Languages</span>
            <span class="quota-val">1 Language</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Monthly Leads</span>
            <span class="quota-val">50 / mo</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Steps / Flow</span>
            <span class="quota-val">Up to 4 Steps</span>
          </div>
        </div>

        <a href="wa-inbox.php" class="btn btn-outline plan-cta">Start Free</a>

        <div class="feat-group-title">What's Included</div>
        <ul class="feat-list">
          <li><span class="feat-icon yes">✓</span><span class="feat-text">1 WhatsApp Business Number</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Text, Quick Buttons &amp; List Menus</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Live Chat Inbox &amp; Manual Replies</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Contacts Table (Completed / Drop-off)</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Pre-filled <code>wa.me</code> Link &amp; Ice Breakers</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">Google Sheets Live Multi-Tab Sync</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">In-Chat Google Calendar &amp; Meet Link</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">Automated Pre-Call Reminders</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">White-Label Custom Branding</span></li>
        </ul>
      </div>

      <!-- TIER 2: STARTER -->
      <div class="plan-card">
        <div class="plan-head">
          <div class="plan-tier-row">
            <span class="plan-tier-name">Starter</span>
            <span class="plan-badge" style="background:#e0f2fe;color:#0369a1;">Solo &amp; SMB</span>
          </div>
          <p class="plan-persona">For solo founders &amp; local businesses qualifying leads in 1 language.</p>
        </div>

        <div class="price-box">
          <div class="price-row">
            <span class="price-currency" data-curr>₹</span>
            <span class="price-amount" data-plan="starter">799</span>
            <span class="price-period">/ month</span>
          </div>
          <div class="price-note" data-note="starter">Billed yearly (₹999/mo monthly)</div>
        </div>

        <div class="quota-box">
          <div class="quota-item">
            <span class="quota-lbl">Chatbot Flows</span>
            <span class="quota-val">3 Flows</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Bot Languages</span>
            <span class="quota-val">1 Language</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Monthly Leads</span>
            <span class="quota-val">500 / mo</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Steps / Flow</span>
            <span class="quota-val">Unlimited</span>
          </div>
        </div>

        <a href="https://wa.me/<?= htmlspecialchars($waPhone) ?>?text=Hi%2C%20I%20want%20to%20subscribe%20to%20the%20Starter%20Plan" target="_blank" class="btn btn-dark plan-cta">Choose Starter</a>

        <div class="feat-group-title">Everything in Free, plus:</div>
        <ul class="feat-list">
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>3 Active Flows</strong> (English or Regional)</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Multi-Select Checkbox Questions</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Conditional Branching &amp; Skip Logic</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Google Sheets Auto-Tab Live Sync</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Instant Lead &amp; 1,000-Quota Email Alerts</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Bot Pause &amp; Human Agent Takeover</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">In-Chat Google Calendar &amp; Meet Link</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">Meta Ad ID Multi-Campaign Routing</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">White-Label Custom Branding</span></li>
        </ul>
      </div>

      <!-- TIER 3: MEDIUM (MOST POPULAR) -->
      <div class="plan-card popular">
        <div class="popular-ribbon">Most Popular</div>
        <div class="plan-head">
          <div class="plan-tier-row">
            <span class="plan-tier-name">Medium</span>
            <span class="plan-badge" style="background:#dcfce7;color:#047857;">Growth &amp; Booking</span>
          </div>
          <p class="plan-persona">In-chat Google Calendar &amp; Meet booking, 3 languages &amp; Ad ID routing.</p>
        </div>

        <div class="price-box">
          <div class="price-row">
            <span class="price-currency" data-curr>₹</span>
            <span class="price-amount" data-plan="medium">1,999</span>
            <span class="price-period">/ month</span>
          </div>
          <div class="price-note" data-note="medium">Billed yearly (₹2,499/mo monthly)</div>
        </div>

        <div class="quota-box">
          <div class="quota-item">
            <span class="quota-lbl">Chatbot Flows</span>
            <span class="quota-val">10 Flows</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Bot Languages</span>
            <span class="quota-val">Up to 3 Langs</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Monthly Leads</span>
            <span class="quota-val">2,500 / mo</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">In-Chat Meet</span>
            <span class="quota-val">Included</span>
          </div>
        </div>

        <a href="https://wa.me/<?= htmlspecialchars($waPhone) ?>?text=Hi%2C%20I%20want%20to%20subscribe%20to%20the%20Medium%20Plan" target="_blank" class="btn btn-primary plan-cta">Get Medium Plan</a>

        <div class="feat-group-title">Everything in Starter, plus:</div>
        <ul class="feat-list">
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>10 Flows &amp; 3 Languages</strong> (EN / TA / HI)</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>In-Chat Google Calendar Slot Picker</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Auto Google Meet Link</strong> on Your Email</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Automated WhatsApp Call Reminders</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Meta Ad ID Routing</strong> (72h Free Window)</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>0%-Spam Direct Google Inbox Emails</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Double-Booking Conflict Protection</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Custom Workspace Logo Upload</span></li>
          <li class="disabled"><span class="feat-icon no">✕</span><span class="feat-text">Full White-Label &amp; Custom Domain SMTP</span></li>
        </ul>
      </div>

      <!-- TIER 4: PRO -->
      <div class="plan-card">
        <div class="plan-head">
          <div class="plan-tier-row">
            <span class="plan-tier-name">Pro</span>
            <span class="plan-badge" style="background:#fef3c7;color:#b45309;">Scale &amp; Agency</span>
          </div>
          <p class="plan-persona">Unlimited flows, all languages, white-label branding &amp; high-volume teams.</p>
        </div>

        <div class="price-box">
          <div class="price-row">
            <span class="price-currency" data-curr>₹</span>
            <span class="price-amount" data-plan="pro">3,999</span>
            <span class="price-period">/ month</span>
          </div>
          <div class="price-note" data-note="pro">Billed yearly (₹4,999/mo monthly)</div>
        </div>

        <div class="quota-box">
          <div class="quota-item">
            <span class="quota-lbl">Chatbot Flows</span>
            <span class="quota-val">Unlimited</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Bot Languages</span>
            <span class="quota-val">Unlimited</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">Monthly Leads</span>
            <span class="quota-val">Unlimited</span>
          </div>
          <div class="quota-item">
            <span class="quota-lbl">White-Label</span>
            <span class="quota-val">100% Custom</span>
          </div>
        </div>

        <a href="https://wa.me/<?= htmlspecialchars($waPhone) ?>?text=Hi%2C%20I%20want%20to%20subscribe%20to%20the%20Pro%20Plan" target="_blank" class="btn btn-dark plan-cta">Upgrade to Pro</a>

        <div class="feat-group-title">Everything in Medium, plus:</div>
        <ul class="feat-list">
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Unlimited Flows, Steps &amp; Leads</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>All Indian &amp; Global Bot Languages</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>100% White-Label Name &amp; Custom Logo</strong></span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Custom Brand Social Links &amp; CTA Footers</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text"><strong>Custom Domain SMTP</strong> (<code>@yourdomain.com</code>)</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Live Reminder Queue Diagnostics &amp; Test</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Multi-Calendar Host Email Switching</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">1-Click Test Data Reset &amp; Cron Monitor</span></li>
          <li><span class="feat-icon yes">✓</span><span class="feat-text">Priority Meta Verification &amp; Onboarding</span></li>
        </ul>
      </div>

    </div>

    <!-- 0% Meta Markup Competitive Advantage Callout -->
    <div class="zero-markup-card">
      <div>
        <h3>Zero Per-Message Markup — Pay Direct Meta Cloud API Rates</h3>
        <p>
          Unlike Wati, Interakt, or AiSensy that add 15%–35% markup on every WhatsApp message, <strong><?= htmlspecialchars($appName) ?></strong> connects straight to your Official Meta WhatsApp Cloud API. Your first 1,000 service replies every month and all 72-hour Click-to-WhatsApp Ad chats cost <strong>₹0</strong>.
        </p>
      </div>
      <div class="meta-rates-grid">
        <div class="meta-rate-pill">
          <strong data-meta-free1>₹0 FREE</strong>
          <span>1,000 Service Msgs / mo</span>
        </div>
        <div class="meta-rate-pill">
          <strong data-meta-free2>₹0 FREE</strong>
          <span>72h Ad Click Chats</span>
        </div>
        <div class="meta-rate-pill">
          <strong data-meta-rate>₹0.115</strong>
          <span>Direct Meta Utility Rate</span>
        </div>
      </div>
    </div>

    <!-- Detailed Feature Comparison Matrix -->
    <section class="section-block">
      <div class="section-head">
        <h2>Compare Every Plan Feature</h2>
        <p>Clear side-by-side breakdown across Free, Starter, Medium, and Pro tiers.</p>
      </div>

      <div class="table-wrap">
        <table class="comp-table">
          <colgroup>
            <col class="col-feat" />
            <col class="col-tier" />
            <col class="col-tier" />
            <col class="col-tier" />
            <col class="col-tier" />
          </colgroup>
          <thead>
            <tr>
              <th>Feature / Capability</th>
              <th>Free</th>
              <th>Starter</th>
              <th class="col-pop">Medium (Popular)</th>
              <th>Pro</th>
            </tr>
          </thead>
          <tbody>
            <!-- Group 1 -->
            <tr class="cat-row"><td colspan="5">1. Chatbot Flow Builder &amp; Languages</td></tr>
            <tr>
              <td>Active Chatbot Workflows</td>
              <td>1 Flow</td>
              <td>3 Flows</td>
              <td class="col-pop"><strong>10 Flows</strong></td>
              <td><strong>Unlimited</strong></td>
            </tr>
            <tr>
              <td>Chatbot Languages Supported</td>
              <td>1 Language (EN)</td>
              <td>1 Language (Any)</td>
              <td class="col-pop"><strong>Up to 3 Languages</strong></td>
              <td><strong>Unlimited</strong></td>
            </tr>
            <tr>
              <td>Monthly Qualified Leads / Sessions</td>
              <td>50 / mo</td>
              <td>500 / mo</td>
              <td class="col-pop"><strong>2,500 / mo</strong></td>
              <td><strong>Unlimited</strong></td>
            </tr>
            <tr>
              <td>Questions &amp; Options per Flow</td>
              <td>Max 4 Steps</td>
              <td>Unlimited</td>
              <td class="col-pop">Unlimited</td>
              <td>Unlimited</td>
            </tr>
            <tr>
              <td>Text, Quick Buttons, List &amp; Closing Message</td>
              <td><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Multi-Select Checkboxes &amp; Dynamic Variables</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Per-Option Conditional Branching &amp; Skip Logic</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Interactive WhatsApp Phone Simulator</td>
              <td><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>

            <!-- Group 2 -->
            <tr class="cat-row"><td colspan="5">2. In-Chat Appointment Booking, Google Meet &amp; Reminders</td></tr>
            <tr>
              <td>In-Chat Google Calendar Date &amp; Time Picker</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Auto Google Meet Link Generation (Your Host Email)</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Real-Time Double-Booking Prevention</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Automated Pre-Call WhatsApp Reminders (30m / 1h / 1d)</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Multi-Day (&gt;24h) Meta Utility Template Reminders</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Live Reminder Queue Monitor &amp; 1-Click Manual Trigger</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop">Basic</td>
              <td><strong>Full Diagnostics</strong></td>
            </tr>

            <!-- Group 3 -->
            <tr class="cat-row"><td colspan="5">3. Meta Ads Routing, Live Inbox &amp; Google Sheets CRM</td></tr>
            <tr>
              <td>Live Chat Inbox + 24h Window Timer</td>
              <td><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Human Takeover (Pause / Resume Bot per Customer)</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Google Sheets Multi-Tab Auto-Column Live Sync</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Meta Click-to-WhatsApp Ad ID Multi-Flow Routing</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><strong>Up to 10 Ads</strong></td>
              <td><strong>Unlimited Ads</strong></td>
            </tr>
            <tr>
              <td>1,000 Monthly Free Quota Tracker &amp; Auto-Pause Guard</td>
              <td><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
              <td class="col-pop"><span class="chk-yes">✓</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>

            <!-- Group 4 -->
            <tr class="cat-row"><td colspan="5">4. White-Label Branding, Email Delivery &amp; Support</td></tr>
            <tr>
              <td>Instant Booking &amp; Quota Milestone Email Alerts</td>
              <td><span class="chk-no">—</span></td>
              <td>Standard</td>
              <td class="col-pop"><strong>0%-Spam Google Direct</strong></td>
              <td><strong>Google Direct + SMTP</strong></td>
            </tr>
            <tr>
              <td>White-Label Workspace Name, Custom Logo &amp; Social Links</td>
              <td>Powered Badge</td>
              <td>Powered Badge</td>
              <td class="col-pop">Custom Logo</td>
              <td><strong>100% White-Label</strong></td>
            </tr>
            <tr>
              <td>Custom Domain Email SMTP (<code>booking@yourdomain.com</code>)</td>
              <td><span class="chk-no">—</span></td>
              <td><span class="chk-no">—</span></td>
              <td class="col-pop"><span class="chk-no">—</span></td>
              <td><span class="chk-yes">✓</span></td>
            </tr>
            <tr>
              <td>Onboarding &amp; Support</td>
              <td>Self-Serve Docs</td>
              <td>Email Support</td>
              <td class="col-pop">WhatsApp &amp; Email</td>
              <td><strong>1-on-1 Dedicated Setup</strong></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- FAQ -->
    <section class="section-block">
      <div class="section-head">
        <h2>Frequently Asked Questions</h2>
        <p>Everything your clients ask before picking a plan.</p>
      </div>

      <div class="faq-grid">
        <div class="faq-card">
          <h4>1. Do you add any markup on Meta WhatsApp message fees?</h4>
          <p>Zero markup. You connect your own Meta WhatsApp Cloud API account. Meta gives 1,000 free service messages every month plus free 72-hour replies on Click-to-WhatsApp Ads. Beyond that, Meta bills ~₹0.115/msg directly.</p>
        </div>
        <div class="faq-card">
          <h4>2. How do multi-language flows work in Medium &amp; Pro?</h4>
          <p>In Starter, you can build flows in any 1 language (e.g. English or Tamil). In Medium (up to 3 languages) and Pro (unlimited), you can run dedicated regional language flows (Tamil, Tanglish, Hindi, English, etc.) triggered by different ads or keywords on the same number.</p>
        </div>
        <div class="faq-card">
          <h4>3. Does the customer leave WhatsApp to book a Google Meet slot?</h4>
          <p>Never! On Medium &amp; Pro plans, live free dates and time slots from your Google Calendar appear directly as native WhatsApp menus. Once tapped, the calendar event and Google Meet link are created automatically on your specified host email.</p>
        </div>
        <div class="faq-card">
          <h4>4. Can I upgrade from Free or Starter later without losing leads?</h4>
          <p>Yes — all your WhatsApp chat history, contacts, workflows, and Google Sheets tabs stay intact when upgrading between Free, Starter, Medium, and Pro.</p>
        </div>
      </div>
    </section>
  </main>

  <footer class="footer">
    &copy; <?= date('Y') ?> <strong><?= htmlspecialchars($bizName) ?></strong> • Powered by <?= htmlspecialchars($appName) ?>.
    &nbsp;|&nbsp; <a href="wa-inbox.php" style="color:var(--primary);font-weight:600;">Sign In to Dashboard →</a>
  </footer>

  <script>
    const PLAN_PRICING = {
      INR: {
        symbol: '₹',
        monthly: {
          free: { price: '0', note: 'No credit card required' },
          starter: { price: '999', note: 'Billed monthly (Save 20% yearly)' },
          medium: { price: '2,499', note: 'Billed monthly (Save 20% yearly)' },
          pro: { price: '4,999', note: 'Billed monthly (Save 20% yearly)' },
        },
        yearly: {
          free: { price: '0', note: 'No credit card required' },
          starter: { price: '799', note: 'Billed yearly (₹999/mo monthly)' },
          medium: { price: '1,999', note: 'Billed yearly (₹2,499/mo monthly)' },
          pro: { price: '3,999', note: 'Billed yearly (₹4,999/mo monthly)' },
        },
      },
      USD: {
        symbol: '$',
        monthly: {
          free: { price: '0', note: 'No credit card required' },
          starter: { price: '19', note: 'Billed monthly (Save 20% yearly)' },
          medium: { price: '49', note: 'Billed monthly (Save 20% yearly)' },
          pro: { price: '99', note: 'Billed monthly (Save 20% yearly)' },
        },
        yearly: {
          free: { price: '0', note: 'No credit card required' },
          starter: { price: '15', note: 'Billed yearly ($19/mo monthly)' },
          medium: { price: '39', note: 'Billed yearly ($49/mo monthly)' },
          pro: { price: '79', note: 'Billed yearly ($99/mo monthly)' },
        },
      },
    };

    let currentBilling = 'yearly';
    let currentCurrency = 'INR';

    function updatePricingUI() {
      const cfg = PLAN_PRICING[currentCurrency];
      const tierSet = cfg[currentBilling];
      document.querySelectorAll('[data-curr]').forEach(el => { el.textContent = cfg.symbol; });
      ['free', 'starter', 'medium', 'pro'].forEach(plan => {
        const amtEl = document.querySelector(`[data-plan="${plan}"]`);
        const noteEl = document.querySelector(`[data-note="${plan}"]`);
        if (amtEl) amtEl.textContent = tierSet[plan].price;
        if (noteEl) noteEl.textContent = tierSet[plan].note;
      });
      document.getElementById('btnMonthly').classList.toggle('active', currentBilling === 'monthly');
      document.getElementById('btnYearly').classList.toggle('active', currentBilling === 'yearly');
      document.getElementById('btnInr').classList.toggle('active', currentCurrency === 'INR');
      document.getElementById('btnUsd').classList.toggle('active', currentCurrency === 'USD');
      const f1 = document.querySelector('[data-meta-free1]');
      const f2 = document.querySelector('[data-meta-free2]');
      const mr = document.querySelector('[data-meta-rate]');
      if (f1) f1.textContent = cfg.symbol + '0 FREE';
      if (f2) f2.textContent = cfg.symbol + '0 FREE';
      if (mr) mr.textContent = currentCurrency === 'INR' ? '₹0.115' : '0% Markup';
    }

    window.setBilling = function(mode) {
      currentBilling = mode;
      updatePricingUI();
    };

    window.setCurrency = function(curr) {
      currentCurrency = curr;
      updatePricingUI();
    };
  </script>
</body>
</html>
