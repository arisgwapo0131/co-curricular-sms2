/**
 * MODULE-PDF-EXPORT.JS
 * Adds a clean "Export PDF" button to all Adviser, SSC, Admin, and Staff modules.
 * - Uses live DB executive reports from report_actions.php when a module maps to one.
 * - Uses clean DOM KPI + Table extraction (stripping Actions/Checkboxes/Buttons) for
 *   Admin/OSA operational modules (Audit Logs, User Directory, Master Data, etc.).
 * - Powered by BCPReportPDF (jsPDF + AutoTable) for crisp, non-messy PDF output.
 */
(function (window, document) {
  'use strict';

  const cfg = window.BCP_MODULE_PDF_CONFIG || {};
  const ALLOWED_ROLES = ['club_adviser', 'ssc', 'admin', 'super_admin', 'staff'];
  if (!cfg.enabled || !ALLOWED_ROLES.includes(cfg.role)) {
    return;
  }

  // Pages where a global module header button should NOT be injected
  const EXCLUDED_PAGES = ['dashboard.php', 'announcements.php', 'roster.php', 'reports.php', 'account.php', 'loading.php'];

  // Map dashboard pages to their canonical live database report in report_actions.php
  const MODULE_REPORT_MAP = {
    'events.php':                   'event_activity_logs',
    'budget.php':                   'budget_requests',
    'roster.php':                   'student_club_memberships',
    'club_directory.php':           'club_directory',
    'achievements.php':             'club_achievement_records',
    'elections.php':                'club_officer_elections',
    'volunteer.php':                'volunteer_hour_tracking',
    'volunteer_hours.php':          'volunteer_hour_tracking',
    'tracking_attendance_list.php': 'attendance_tracker',
    'tracking_history.php':         'attendance_tracker'
  };

  function getCurrentPageFile() {
    const path = (window.location.pathname || '').split('?')[0];
    const seg = path.substring(path.lastIndexOf('/') + 1).toLowerCase();
    return seg || 'dashboard.php';
  }

  function injectButtonStyles() {
    if (document.getElementById('bcp-module-pdf-styles')) return;
    const style = document.createElement('style');
    style.id = 'bcp-module-pdf-styles';
    style.textContent = `
      .bcp-mod-pdf-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        padding: 8px 14px;
        background: #dc2626;
        color: #ffffff !important;
        border: none;
        border-radius: 9px;
        font-size: 0.82rem;
        font-weight: 700;
        cursor: pointer;
        box-shadow: 0 2px 6px rgba(220, 38, 38, 0.22);
        transition: background 0.15s ease, transform 0.15s ease, box-shadow 0.15s ease;
        white-space: nowrap;
        line-height: 1.2;
        text-decoration: none;
        flex-shrink: 0;
      }
      .bcp-mod-pdf-btn:hover {
        background: #b91c1c;
        transform: translateY(-1px);
        box-shadow: 0 4px 10px rgba(220, 38, 38, 0.3);
      }
      .bcp-mod-pdf-btn:disabled {
        background: #64748b;
        cursor: wait;
        transform: none;
        box-shadow: none;
      }
      @media print {
        .bcp-mod-pdf-btn { display: none !important; }
      }
    `;
    document.head.appendChild(style);
  }

  function showNotice(msg, isError) {
    if (typeof window.showToast === 'function') {
      try {
        window.showToast(msg, isError ? 'error' : 'success');
        return;
      } catch (e) {}
    }
    const toast = document.getElementById('toast');
    if (toast) {
      toast.textContent = msg;
      toast.style.display = 'block';
      toast.style.background = isError ? '#dc2626' : '#059669';
      toast.style.color = '#ffffff';
      clearTimeout(toast._pdfTimer);
      toast._pdfTimer = setTimeout(() => { toast.style.display = 'none'; }, 3400);
    }
  }

  function cleanCellText(el) {
    if (!el) return '';
    // Clone and remove interactive controls (buttons, inputs, hidden elements)
    const clone = el.cloneNode(true);
    clone.querySelectorAll('button, input, select, textarea, script, style, .sr-only').forEach((n) => n.remove());
    return (clone.textContent || '').replace(/\s+/g, ' ').trim();
  }

  /**
   * Extract clean structured report payload from the active module page's visible
   * KPI cards and primary data table (used for Admin/Staff pages without a dedicated report_actions type).
   */
  function extractPageReportPayload(pageFile) {
    const titleEl = document.querySelector('.page-title-bar .page-title, .page-title-bar h1, .page-title-bar h2, h1.page-title');
    let pageTitle = titleEl ? cleanCellText(titleEl) : document.title.replace(/\s*[–-]\s*BCP.*$/i, '').trim();
    if (!pageTitle) pageTitle = 'Institutional Module Report';

    // 1. Extract visible KPI / summary cards (up to 4 clean cards)
    const summaryCards = [];
    const cardSelectors = [
      '.kpi-card', '.stat-card', '.metric-card', '.summary-card',
      '.stats-card', '.admin-stat-card', '.health-card'
    ];
    const seenLabels = new Set();
    document.querySelectorAll(cardSelectors.join(',')).forEach((card) => {
      if (summaryCards.length >= 4) return;
      if (card.offsetParent === null) return; // skip hidden tabs/modals
      const valEl = card.querySelector('.kpi-val, .stat-val, .metric-val, .stat-value, .kpi-value, .summary-val, h3, .count, .number');
      const lblEl = card.querySelector('.kpi-lbl, .stat-lbl, .metric-lbl, .stat-label, .kpi-label, .summary-lbl, .label, p, small');
      const val = cleanCellText(valEl);
      const lbl = cleanCellText(lblEl);
      if (val && lbl && !seenLabels.has(lbl.toLowerCase())) {
        seenLabels.add(lbl.toLowerCase());
        summaryCards.push({ label: lbl, value: val, color: '#063469' });
      }
    });

    // 2. Find the largest visible data table on the page (excluding modals)
    let bestTable = null;
    let bestScore = -1;
    document.querySelectorAll('table').forEach((tbl) => {
      if (tbl.closest('.modal, .modal-overlay, [role="dialog"]')) return;
      if (tbl.offsetParent === null) return;
      const ths = tbl.querySelectorAll('thead th');
      const trs = tbl.querySelectorAll('tbody tr');
      if (!ths.length) return;
      const score = trs.length * 10 + ths.length;
      if (score > bestScore) {
        bestScore = score;
        bestTable = tbl;
      }
    });

    const columns = [];
    const keepColIndices = [];
    const data = [];

    if (bestTable) {
      const ths = bestTable.querySelectorAll('thead th');
      ths.forEach((th, idx) => {
        const hasCheckbox = !!th.querySelector('input[type="checkbox"]');
        const label = cleanCellText(th);
        const lower = label.toLowerCase();
        // Exclude checkbox & Action/Manage columns so PDF stays clean and executive
        if (hasCheckbox || !label || /^(action|actions|manage|options|select|controls)$/i.test(lower)) {
          return;
        }
        columns.push(label);
        keepColIndices.push(idx);
      });

      const bodyRows = bestTable.querySelectorAll('tbody tr');
      bodyRows.forEach((tr) => {
        if (tr.style.display === 'none') return;
        const tds = tr.querySelectorAll('td');
        if (!tds.length) return;
        // Skip empty-state single-cell colspan rows
        if (tds.length === 1 && tds[0].hasAttribute('colspan')) return;

        const rowVals = keepColIndices.map((ci) => cleanCellText(tds[ci]));
        if (rowVals.some((v) => v !== '')) {
          data.push(rowVals);
        }
      });
    }

    const roleScopeMap = {
      super_admin: { name: 'Institutional Core System (Root Authority)', code: 'BCP-ROOT' },
      admin:       { name: 'Institutional System Administration', code: 'BCP-ADMIN' },
      staff:       { name: 'Office of Student Affairs (OSA)', code: 'BCP-OSA' },
      ssc:         { name: 'Supreme Student Council (SSC)', code: 'BCP-SSC' },
      club_adviser:{ name: 'Assigned Organization Scope', code: 'BCP-ORG' }
    };

    return {
      title: pageTitle + ' Report',
      report_type: pageFile.replace('.php', ''),
      club: roleScopeMap[cfg.role] || { name: 'Bestlink College of the Philippines', code: 'BCP' },
      date_generated: new Date().toLocaleString('en-US', {
        year: 'numeric', month: 'long', day: 'numeric',
        hour: 'numeric', minute: '2-digit', hour12: true
      }),
      executive_summary: {
        headline: 'Module Snapshot: ' + pageTitle,
        narrative: 'This official institutional PDF report was exported directly from the ' + pageTitle + ' module with ' + data.length + ' active record(s) reflected from the live database.',
        key_findings: [
          'Source Module: ' + pageTitle + ' (' + pageFile + ')',
          'Active Ledger Entries Captured: ' + data.length + ' verified database record(s)',
          'Exported by: ' + (cfg.userName || 'Authorized Officer') + ' (' + (cfg.role || '').toUpperCase() + ')'
        ]
      },
      summary_cards: summaryCards,
      columns: columns,
      data: data
    };
  }

  async function handleModulePdfExport(btnEl, pageFile) {
    const origHtml = btnEl.innerHTML;
    btnEl.disabled = true;
    btnEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Exporting PDF...';

    try {
      if (!window.BCPReportPDF || typeof window.BCPReportPDF.generate !== 'function') {
        throw new Error('PDF exporter is still loading. Please try again in a moment.');
      }

      const mappedReportType = MODULE_REPORT_MAP[pageFile] || null;
      let payload = null;

      if (mappedReportType) {
        const fd = new FormData();
        fd.append('action', 'get_report');
        fd.append('report_type', mappedReportType);
        const resp = await fetch('../shared/report_actions.php', { method: 'POST', body: fd });
        const json = await resp.json();
        if (json && json.success) {
          payload = json;
        }
      }

      // Fallback or non-mapped Admin/Staff modules: clean DOM KPI + Table extraction
      if (!payload) {
        payload = extractPageReportPayload(pageFile);
      }

      const res = await window.BCPReportPDF.generate(payload, {
        userName: cfg.userName || '',
        userRole: cfg.role || '',
        logoSrc: (cfg.appRoot || '../') + 'images/BCP_LOGO.png'
      });

      showNotice('PDF exported: ' + res.filename + ' (' + res.pages + ' page' + (res.pages > 1 ? 's' : '') + ')', false);
    } catch (err) {
      console.error('[BCP Module PDF Export]', err);
      showNotice('PDF export failed: ' + (err.message || 'Unknown error'), true);
    } finally {
      btnEl.disabled = false;
      btnEl.innerHTML = origHtml;
    }
  }

  function mountExportButton() {
    const pageFile = getCurrentPageFile();
    if (EXCLUDED_PAGES.includes(pageFile)) return;

    const titleBar = document.querySelector('.page-title-bar');
    if (!titleBar || titleBar.querySelector('.bcp-mod-pdf-btn')) return;

    injectButtonStyles();

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'bcp-mod-pdf-btn';
    btn.title = 'Export a clean official PDF report of this module';
    btn.innerHTML = '<i class="fa-solid fa-file-pdf"></i> Export PDF';
    btn.addEventListener('click', function () {
      handleModulePdfExport(btn, pageFile);
    });

    // Check if titleBar already has a right-side action container
    const children = Array.from(titleBar.children).filter((el) => el.nodeType === 1);
    const lastChild = children[children.length - 1];
    const hasActionGroup =
      lastChild &&
      children.length >= 2 &&
      lastChild.tagName === 'DIV' &&
      (lastChild.querySelector('button, a.btn, .btn, .org-scope-badge') ||
        /action|btn|right|controls|toolbar/i.test(lastChild.className || ''));

    if (hasActionGroup) {
      // Place cleanly inside existing right-side action flex group
      const cs = window.getComputedStyle(lastChild);
      if (cs.display !== 'flex' && cs.display !== 'inline-flex') {
        lastChild.style.display = 'flex';
        lastChild.style.alignItems = 'center';
        lastChild.style.gap = '10px';
        lastChild.style.flexWrap = 'wrap';
      }
      lastChild.appendChild(btn);
    } else {
      // Ensure titleBar is a clean flex row with space-between
      const cs = window.getComputedStyle(titleBar);
      if (cs.display !== 'flex') {
        titleBar.style.display = 'flex';
      }
      titleBar.style.alignItems = 'center';
      titleBar.style.justifyContent = 'space-between';
      titleBar.style.flexWrap = 'wrap';
      titleBar.style.gap = '12px';
      titleBar.appendChild(btn);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mountExportButton);
  } else {
    mountExportButton();
  }
})(window, document);
