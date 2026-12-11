/**
 * REPORT-PDF-EXPORTER.JS
 * Clean, Executive-Grade Institutional PDF Report Generator
 * Bestlink College of the Philippines — Co-Curricular Management System
 * Uses locally bundled jsPDF + jsPDF-AutoTable (100% offline & cloud compatible).
 */
(function (window) {
  'use strict';

  let cachedLogoDataUrl = null;

  /**
   * Normalize text for PDF standard fonts (WinAnsiEncoding) so symbols like ₱,
   * curly quotes, em-dashes, or HTML entities never render as garbled characters.
   */
  function sanitizePdfText(val) {
    if (val === null || val === undefined) return '';
    let s = String(val);
    // Strip HTML tags if any
    s = s.replace(/<[^>]*>/g, ' ');
    // Decode common HTML entities
    const entities = {
      '&amp;': '&',
      '&lt;': '<',
      '&gt;': '>',
      '&quot;': '"',
      '&#39;': "'",
      '&apos;': "'",
      '&nbsp;': ' ',
      '&bull;': '-',
      '&ndash;': '-',
      '&mdash;': '-',
      '&copy;': '(c)'
    };
    s = s.replace(/&(amp|lt|gt|quot|#39|apos|nbsp|bull|ndash|mdash|copy);/gi, (m) => entities[m.toLowerCase()] || ' ');
    // Replace currency & typographic Unicode characters cleanly
    s = s
      .replace(/₱/g, 'PHP ')
      .replace(/[\u2013\u2014\u2212]/g, '-')
      .replace(/[\u2018\u2019]/g, "'")
      .replace(/[\u201C\u201D]/g, '"')
      .replace(/\u2022/g, '-')
      .replace(/\u2026/g, '...')
      .replace(/\u00A0/g, ' ')
      // Strip any remaining non-Latin1/emoji characters that break WinAnsi fonts
      .replace(/[^\x20-\x7E\xA1-\xFF\n]/g, '')
      .replace(/[ \t]+/g, ' ')
      .trim();
    return s;
  }

  /**
   * Convert hex color string (#2563eb) into [r, g, b] tuple.
   */
  function hexToRgb(hex, fallback) {
    const fb = fallback || [37, 99, 235];
    if (!hex || typeof hex !== 'string') return fb;
    const clean = hex.replace('#', '').trim();
    if (clean.length === 3) {
      return [
        parseInt(clean[0] + clean[0], 16) || fb[0],
        parseInt(clean[1] + clean[1], 16) || fb[1],
        parseInt(clean[2] + clean[2], 16) || fb[2]
      ];
    }
    if (clean.length === 6) {
      return [
        parseInt(clean.slice(0, 2), 16) || fb[0],
        parseInt(clean.slice(2, 4), 16) || fb[1],
        parseInt(clean.slice(4, 6), 16) || fb[2]
      ];
    }
    return fb;
  }

  /**
   * Load the BCP logo as a crisp PNG Data URL (cached after first load).
   */
  function loadLogoDataUrl(logoSrc) {
    if (cachedLogoDataUrl !== null) {
      return Promise.resolve(cachedLogoDataUrl);
    }
    return new Promise((resolve) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = function () {
        try {
          const size = 180;
          const canvas = document.createElement('canvas');
          canvas.width = size;
          canvas.height = size;
          const ctx = canvas.getContext('2d');
          ctx.clearRect(0, 0, size, size);
          // Maintain aspect ratio centered
          const scale = Math.min(size / img.width, size / img.height);
          const w = img.width * scale;
          const h = img.height * scale;
          ctx.drawImage(img, (size - w) / 2, (size - h) / 2, w, h);
          cachedLogoDataUrl = canvas.toDataURL('image/png');
          resolve(cachedLogoDataUrl);
        } catch (e) {
          cachedLogoDataUrl = '';
          resolve('');
        }
      };
      img.onerror = function () {
        cachedLogoDataUrl = '';
        resolve('');
      };
      img.src = logoSrc || '../images/BCP_LOGO.png';
    });
  }

  /**
   * Format role label cleanly for the PDF metadata block.
   */
  function formatRoleLabel(role) {
    const map = {
      super_admin: 'Super Administrator',
      admin: 'System Administrator',
      staff: 'OSA Staff',
      ssc: 'Supreme Student Council (SSC)',
      club_adviser: 'Club Adviser'
    };
    return map[role] || 'Authorized Officer';
  }

  /**
   * Generate and download a clean, structured institutional PDF report.
   * @param {Object} rpt Report payload from report_actions.php
   * @param {Object} opts Optional metadata { userName, userRole, refCode, logoSrc, activeSearch }
   */
  async function generateCleanReportPDF(rpt, opts) {
    if (!window.jspdf || !window.jspdf.jsPDF) {
      throw new Error('PDF generator library failed to load. Please refresh the page and try again.');
    }

    const options = opts || {};
    const { jsPDF } = window.jspdf;

    const cols = Array.isArray(rpt.columns) ? rpt.columns.map(sanitizePdfText) : [];
    let rows = Array.isArray(rpt.data) ? rpt.data : [];

    // Respect search filter if user filtered the preview table
    const searchQ = (options.activeSearch || '').toLowerCase().trim();
    if (searchQ && rows.length) {
      rows = rows.filter((r) => r.some((cell) => String(cell || '').toLowerCase().includes(searchQ)));
    }

    // Choose Landscape A4 automatically for wide tables (6+ columns) so columns never squish
    const isLandscape = cols.length >= 6;
    const doc = new jsPDF({
      orientation: isLandscape ? 'landscape' : 'portrait',
      unit: 'mm',
      format: 'a4',
      compress: true
    });

    const pageW = doc.internal.pageSize.getWidth();
    const pageH = doc.internal.pageSize.getHeight();
    const margin = 14;
    const contentW = pageW - margin * 2;
    const bottomSafeY = pageH - 18;

    // Color Palette (Official BCP Navy & Slate)
    const NAVY = [6, 52, 105];
    const NAVY_LIGHT = [239, 246, 255];
    const GOLD = [245, 158, 11];
    const SLATE_900 = [15, 23, 42];
    const SLATE_600 = [71, 85, 105];
    const SLATE_400 = [148, 163, 184];
    const BORDER = [203, 213, 225];
    const SOFT_BG = [248, 250, 252];

    const titleText = sanitizePdfText(rpt.title || 'Institutional Performance Report');
    const clubName = sanitizePdfText((rpt.club && rpt.club.name) ? rpt.club.name : 'Bestlink College of the Philippines');
    const clubCode = sanitizePdfText((rpt.club && rpt.club.code) ? rpt.club.code : 'BCP');
    const dateGen = sanitizePdfText(rpt.date_generated || new Date().toLocaleString());
    const refCode = sanitizePdfText(options.refCode || ('BCP-RPT-' + Math.floor(100000 + Math.random() * 900000)));
    const preparedBy = sanitizePdfText(
      (options.userName ? options.userName + ' (' + formatRoleLabel(options.userRole) + ')' : formatRoleLabel(options.userRole))
    );

    const logoDataUrl = await loadLogoDataUrl(options.logoSrc || '../images/BCP_LOGO.png');

    // Helper: Ensure enough vertical space before drawing a block
    let y = 0;
    function ensureSpace(neededMm) {
      if (y + neededMm > bottomSafeY) {
        doc.addPage();
        y = 18;
      }
    }

    // Helper: Draw a clean section header bar
    function drawSectionHeader(sectionNum, label) {
      ensureSpace(14);
      doc.setFillColor(...NAVY_LIGHT);
      doc.setDrawColor(191, 219, 254);
      doc.setLineWidth(0.3);
      doc.roundedRect(margin, y, contentW, 7.5, 1.5, 1.5, 'FD');

      // Left accent stripe
      doc.setFillColor(...NAVY);
      doc.rect(margin, y, 2.2, 7.5, 'F');

      doc.setFont('helvetica', 'bold');
      doc.setFontSize(8.5);
      doc.setTextColor(...NAVY);
      doc.text(('SECTION ' + sectionNum + ': ' + label).toUpperCase(), margin + 5.5, y + 5.1);
      y += 10.5;
    }

    // ==========================================================
    // 1. INSTITUTIONAL LETTERHEAD BANNER
    // ==========================================================
    const headerH = 26;
    doc.setFillColor(...NAVY);
    doc.rect(0, 0, pageW, headerH, 'F');

    // Gold bottom accent strip
    doc.setFillColor(...GOLD);
    doc.rect(0, headerH, pageW, 1.2, 'F');

    let textStartX = margin;
    if (logoDataUrl) {
      // White circular backdrop for logo
      doc.setFillColor(255, 255, 255);
      doc.circle(margin + 9, headerH / 2, 8.8, 'F');
      doc.addImage(logoDataUrl, 'PNG', margin + 1.5, headerH / 2 - 7.5, 15, 15);
      textStartX = margin + 22;
    }

    doc.setFont('helvetica', 'bold');
    doc.setFontSize(13.5);
    doc.setTextColor(255, 255, 255);
    doc.text('BESTLINK COLLEGE OF THE PHILIPPINES', textStartX, 11);

    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8.2);
    doc.setTextColor(191, 219, 254);
    doc.text('Office of Student Affairs & Services  |  Co-Curricular Management System', textStartX, 16.5);

    doc.setFontSize(7.5);
    doc.setTextColor(226, 232, 240);
    doc.text('Official Institutional Performance & Governance Report', textStartX, 21.2);

    // Right-side reference badge
    const badgeW = 46;
    const badgeX = pageW - margin - badgeW;
    doc.setFillColor(255, 255, 255);
    doc.roundedRect(badgeX, 5.5, badgeW, 14.5, 2, 2, 'F');
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(6.8);
    doc.setTextColor(...SLATE_600);
    doc.text('DOCUMENT REFERENCE', badgeX + badgeW / 2, 10.2, { align: 'center' });
    doc.setFont('courier', 'bold');
    doc.setFontSize(8.5);
    doc.setTextColor(...NAVY);
    doc.text(refCode, badgeX + badgeW / 2, 16.2, { align: 'center' });

    y = headerH + 6.5;

    // ==========================================================
    // 2. REPORT TITLE & METADATA MATRIX
    // ==========================================================
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(12.5);
    doc.setTextColor(...SLATE_900);
    const titleLines = doc.splitTextToSize(titleText, contentW);
    doc.text(titleLines, margin, y);
    y += titleLines.length * 5.2 + 2.5;

    // 2x3 Clean Metadata Box
    const metaCols = 3;
    const metaColW = contentW / metaCols;
    const metaItems = [
      { lbl: 'TARGET SCOPE / ORGANIZATION', val: clubName + ' (' + clubCode + ')' },
      { lbl: 'REPORTING CYCLE', val: 'Academic Year 2025-2026' },
      { lbl: 'DATE & TIME GENERATED', val: dateGen },
      { lbl: 'PREPARED BY', val: preparedBy },
      { lbl: 'CLASSIFICATION', val: 'Official Institutional Record' },
      { lbl: 'LEDGER ENTRIES', val: rows.length + ' Record(s)' + (searchQ ? ' (Filtered)' : '') }
    ];

    const metaRowH = 12;
    const metaTotalH = metaRowH * 2;
    doc.setFillColor(...SOFT_BG);
    doc.setDrawColor(...BORDER);
    doc.setLineWidth(0.28);
    doc.roundedRect(margin, y, contentW, metaTotalH, 2, 2, 'FD');

    // Horizontal middle divider
    doc.line(margin, y + metaRowH, margin + contentW, y + metaRowH);
    // Vertical dividers
    for (let c = 1; c < metaCols; c++) {
      const vx = margin + metaColW * c;
      doc.line(vx, y, vx, y + metaTotalH);
    }

    metaItems.forEach((item, idx) => {
      const rowIdx = Math.floor(idx / metaCols);
      const colIdx = idx % metaCols;
      const cellX = margin + colIdx * metaColW + 3;
      const cellY = y + rowIdx * metaRowH;

      doc.setFont('helvetica', 'bold');
      doc.setFontSize(6.3);
      doc.setTextColor(...SLATE_600);
      doc.text(item.lbl, cellX, cellY + 4.2);

      doc.setFont('helvetica', 'bold');
      doc.setFontSize(7.8);
      doc.setTextColor(...SLATE_900);
      const clipped = doc.splitTextToSize(item.val, metaColW - 6)[0] || '';
      doc.text(clipped, cellX, cellY + 9.2);
    });

    y += metaTotalH + 6.5;

    // ==========================================================
    // 3. SECTION I: EXECUTIVE SUMMARY & KEY FINDINGS
    // ==========================================================
    if (rpt.executive_summary) {
      const es = rpt.executive_summary;
      drawSectionHeader('I', 'Executive Summary & Operational Digest');

      const headline = sanitizePdfText(es.headline || '');
      const narrative = sanitizePdfText(es.narrative || '');
      const findings = Array.isArray(es.key_findings) ? es.key_findings.map(sanitizePdfText).filter(Boolean) : [];

      doc.setFont('helvetica', 'normal');
      doc.setFontSize(8.5);
      const narLines = narrative ? doc.splitTextToSize(narrative, contentW - 8) : [];

      let findingsLinesCount = 0;
      const wrappedFindings = findings.map((f) => {
        const lines = doc.splitTextToSize(f, contentW - 14);
        findingsLinesCount += lines.length;
        return lines;
      });

      const boxH =
        (headline ? 6.5 : 0) +
        (narLines.length * 4.2) +
        (findings.length ? 3.5 + findingsLinesCount * 4.1 + findings.length * 1.2 : 0) +
        7;

      ensureSpace(Math.min(boxH, 70));

      doc.setFillColor(255, 255, 255);
      doc.setDrawColor(...BORDER);
      doc.setLineWidth(0.28);
      doc.roundedRect(margin, y, contentW, boxH, 2, 2, 'FD');

      let cy = y + 5.5;
      if (headline) {
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(9.2);
        doc.setTextColor(...NAVY);
        doc.text(headline, margin + 4, cy);
        cy += 5.5;
      }

      if (narLines.length) {
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(8.4);
        doc.setTextColor(...SLATE_900);
        doc.text(narLines, margin + 4, cy);
        cy += narLines.length * 4.2 + 2.5;
      }

      if (wrappedFindings.length) {
        doc.setDrawColor(226, 232, 240);
        doc.line(margin + 4, cy - 1, margin + contentW - 4, cy - 1);
        cy += 2.5;

        wrappedFindings.forEach((lines) => {
          doc.setFillColor(...NAVY);
          doc.circle(margin + 6, cy - 1.1, 0.9, 'F');
          doc.setFont('helvetica', 'normal');
          doc.setFontSize(8.1);
          doc.setTextColor(...SLATE_600);
          doc.text(lines, margin + 9.5, cy);
          cy += lines.length * 4.1 + 1.2;
        });
      }

      y += boxH + 6.5;
    }

    // ==========================================================
    // 4. SECTION II: INSTITUTIONAL KPI SCORECARD
    // ==========================================================
    if (Array.isArray(rpt.summary_cards) && rpt.summary_cards.length) {
      drawSectionHeader('II', 'Institutional KPI Scorecard & Metrics');

      const cards = rpt.summary_cards;
      const perRow = Math.min(cards.length, 4);
      const gap = 3.5;
      const cardW = (contentW - gap * (perRow - 1)) / perRow;
      const cardH = 18.5;

      for (let i = 0; i < cards.length; i += perRow) {
        ensureSpace(cardH + 4);
        const slice = cards.slice(i, i + perRow);
        slice.forEach((c, idx) => {
          const cx = margin + idx * (cardW + gap);
          const rgb = hexToRgb(c.color, NAVY);

          doc.setFillColor(255, 255, 255);
          doc.setDrawColor(...BORDER);
          doc.setLineWidth(0.28);
          doc.roundedRect(cx, y, cardW, cardH, 1.8, 1.8, 'FD');

          // Top colored accent bar
          doc.setFillColor(...rgb);
          doc.rect(cx, y, cardW, 1.6, 'F');

          // Value
          const valStr = sanitizePdfText(c.value);
          doc.setFont('helvetica', 'bold');
          doc.setFontSize(valStr.length > 16 ? 9.2 : 11.5);
          doc.setTextColor(...SLATE_900);
          const clippedVal = doc.splitTextToSize(valStr, cardW - 6)[0] || '';
          doc.text(clippedVal, cx + 3.5, y + 9.2);

          // Label
          const lblStr = sanitizePdfText(c.label).toUpperCase();
          doc.setFont('helvetica', 'bold');
          doc.setFontSize(6.6);
          doc.setTextColor(...SLATE_600);
          const clippedLbl = doc.splitTextToSize(lblStr, cardW - 6)[0] || '';
          doc.text(clippedLbl, cx + 3.5, y + 14.8);
        });
        y += cardH + 4;
      }
      y += 2.5;
    }

    // ==========================================================
    // 5. SECTION III: CATEGORICAL PERFORMANCE BREAKDOWN
    // ==========================================================
    if (rpt.breakdown && Array.isArray(rpt.breakdown.rows) && rpt.breakdown.rows.length) {
      const bd = rpt.breakdown;
      drawSectionHeader('III', sanitizePdfText(bd.title || 'Categorical Performance & Distribution Breakdown'));

      const bdHeaders = (bd.headers || ['Category', 'Count', 'Share', 'Status']).map(sanitizePdfText);
      const bdBody = bd.rows.map((r) => [
        sanitizePdfText(r.category),
        sanitizePdfText(r.count),
        sanitizePdfText(r.share),
        sanitizePdfText(r.status)
      ]);

      doc.autoTable({
        startY: y,
        head: [bdHeaders],
        body: bdBody,
        margin: { left: margin, right: margin, top: 18, bottom: 18 },
        theme: 'grid',
        styles: {
          font: 'helvetica',
          fontSize: 8.2,
          cellPadding: { top: 2.6, right: 3.2, bottom: 2.6, left: 3.2 },
          textColor: SLATE_900,
          lineColor: BORDER,
          lineWidth: 0.2,
          overflow: 'linebreak',
          valign: 'middle'
        },
        headStyles: {
          fillColor: NAVY,
          textColor: [255, 255, 255],
          fontStyle: 'bold',
          fontSize: 8.2
        },
        alternateRowStyles: {
          fillColor: SOFT_BG
        },
        columnStyles: {
          0: { fontStyle: 'bold' },
          2: { halign: 'center' },
          3: { halign: 'center', fontStyle: 'bold' }
        },
        rowPageBreak: 'avoid'
      });

      y = doc.lastAutoTable.finalY + 7;
    }

    // ==========================================================
    // 6. SECTION IV: CONSOLIDATED MASTER LEDGER TABLE
    // ==========================================================
    if (cols.length) {
      drawSectionHeader('IV', 'Consolidated Activity & Records Ledger (' + rows.length + ' Entries)');

      const cleanRows = rows.length
        ? rows.map((row) => row.map((cell) => sanitizePdfText(cell)))
        : [[{ content: 'No records found for this reporting period.', colSpan: cols.length, styles: { halign: 'center', textColor: SLATE_400, fontStyle: 'italic' } }]];

      doc.autoTable({
        startY: y,
        head: [cols],
        body: cleanRows,
        margin: { left: margin, right: margin, top: 18, bottom: 18 },
        theme: 'grid',
        showHead: 'everyPage',
        styles: {
          font: 'helvetica',
          fontSize: cols.length >= 7 ? 7.4 : 8.0,
          cellPadding: { top: 2.3, right: 2.6, bottom: 2.3, left: 2.6 },
          textColor: SLATE_900,
          lineColor: BORDER,
          lineWidth: 0.18,
          overflow: 'linebreak',
          valign: 'middle'
        },
        headStyles: {
          fillColor: NAVY,
          textColor: [255, 255, 255],
          fontStyle: 'bold',
          fontSize: cols.length >= 7 ? 7.5 : 8.0
        },
        alternateRowStyles: {
          fillColor: SOFT_BG
        },
        rowPageBreak: 'avoid'
      });

      y = doc.lastAutoTable.finalY + 8;
    }

    // ==========================================================
    // 7. SECTION V: INSTITUTIONAL CERTIFICATION & SIGN-OFFS
    // ==========================================================
    // Keep the entire signature block together on one page
    ensureSpace(38);
    drawSectionHeader('V', 'Institutional Verification & Certification Sign-Offs');

    const signBoxes = [
      { role: 'PREPARED BY', name: options.userName || 'Student Governance Officer', desig: formatRoleLabel(options.userRole) },
      { role: 'REVIEWED & ENDORSED BY', name: 'Faculty Club Adviser / SSC Lead', desig: 'Co-Curricular Affairs Supervision' },
      { role: 'APPROVED & CERTIFIED BY', name: 'Director / Dean of Student Affairs', desig: 'Office of Student Affairs & Services (OSAS)' }
    ];

    const sigGap = 6;
    const sigW = (contentW - sigGap * 2) / 3;
    const sigH = 24;

    signBoxes.forEach((sb, idx) => {
      const sx = margin + idx * (sigW + sigGap);
      doc.setFillColor(...SOFT_BG);
      doc.setDrawColor(...BORDER);
      doc.setLineWidth(0.25);
      doc.roundedRect(sx, y, sigW, sigH, 1.5, 1.5, 'FD');

      doc.setFont('helvetica', 'bold');
      doc.setFontSize(6.5);
      doc.setTextColor(...SLATE_600);
      doc.text(sb.role, sx + sigW / 2, y + 4.8, { align: 'center' });

      // Signature line
      doc.setDrawColor(...SLATE_600);
      doc.setLineWidth(0.3);
      doc.line(sx + 6, y + 14.5, sx + sigW - 6, y + 14.5);

      doc.setFont('helvetica', 'bold');
      doc.setFontSize(7.8);
      doc.setTextColor(...SLATE_900);
      doc.text(sanitizePdfText(sb.name), sx + sigW / 2, y + 18.6, { align: 'center' });

      doc.setFont('helvetica', 'normal');
      doc.setFontSize(6.6);
      doc.setTextColor(...SLATE_600);
      doc.text(sanitizePdfText(sb.desig), sx + sigW / 2, y + 22.0, { align: 'center' });
    });

    // ==========================================================
    // 8. RUNNING HEADER (PAGE 2+) & FOOTER ON EVERY PAGE
    // ==========================================================
    const totalPages = doc.internal.getNumberOfPages();
    for (let p = 1; p <= totalPages; p++) {
      doc.setPage(p);

      // Subtle continuation header on pages 2..N
      if (p > 1) {
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7.5);
        doc.setTextColor(...NAVY);
        doc.text('BESTLINK COLLEGE OF THE PHILIPPINES  |  ' + titleText, margin, 10.5);
        doc.setFont('courier', 'normal');
        doc.setFontSize(7.2);
        doc.setTextColor(...SLATE_600);
        doc.text(refCode, pageW - margin, 10.5, { align: 'right' });
        doc.setDrawColor(...BORDER);
        doc.setLineWidth(0.25);
        doc.line(margin, 12.5, pageW - margin, 12.5);
      }

      // Running footer on every page
      const footerY = pageH - 9;
      doc.setDrawColor(...BORDER);
      doc.setLineWidth(0.25);
      doc.line(margin, footerY - 3.5, pageW - margin, footerY - 3.5);

      doc.setFont('helvetica', 'normal');
      doc.setFontSize(7.2);
      doc.setTextColor(...SLATE_600);
      doc.text('Bestlink College of the Philippines  |  Official Institutional Report', margin, footerY);
      doc.text('Ref: ' + refCode + '  |  Generated: ' + dateGen, pageW / 2, footerY, { align: 'center' });

      doc.setFont('helvetica', 'bold');
      doc.setTextColor(...NAVY);
      doc.text('Page ' + p + ' of ' + totalPages, pageW - margin, footerY, { align: 'right' });
    }

    // Build clean downloadable filename
    const slug = titleText.replace(/[^a-zA-Z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 60) || 'BCP_Report';
    const stamp = new Date().toISOString().slice(0, 10);
    const filename = 'BCP_' + slug + '_' + stamp + '.pdf';

    doc.save(filename);
    return { filename, pages: totalPages, rows: rows.length };
  }

  window.BCPReportPDF = {
    generate: generateCleanReportPDF,
    sanitize: sanitizePdfText
  };
})(window);
