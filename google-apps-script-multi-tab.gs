/**
 * Reach Skyline — Zero-Maintenance Multi-Tab Google Apps Script (1-Time Setup Forever!)
 *
 * How it works:
 * 1. Website Funnel leads -> automatically saved in "Website Funnel" tab.
 * 2. WhatsApp "Reach Skyline Qualification Funnel" -> automatically saved in "WA - Reach Skyline Qualification Funnel" tab.
 * 3. ANY new WhatsApp workflow you create tomorrow in wa-inbox.php (e.g. "Job Application Form")
 *    -> automatically creates a brand-new tab + adds readable Question columns WITHOUT touching this script again!
 *
 * Setup (Only 1 time, ~60 seconds):
 * 1. Open your Google Sheet -> Extensions -> Apps Script.
 * 2. Replace existing Code.gs content with this entire file and Save.
 * 3. Click Deploy -> Manage deployments -> Edit (pencil icon) -> Version: "New version" -> Deploy.
 *    (Keeping "Manage deployments -> Edit" keeps the SAME GOOGLE_SCRIPT_URL!)
 */

function doPost(e) {
  var lock = LockService.getScriptLock();
  lock.waitLock(15000);

  try {
    var raw = (e && e.postData && e.postData.contents) ? e.postData.contents : '{}';
    var data = JSON.parse(raw);

    var ss = SpreadsheetApp.getActiveSpreadsheet();
    var tabName = sanitizeTabName_(data.sheetTab || data.workflowName || 'Website Funnel');
    var sheet = ss.getSheetByName(tabName);

    var baseHeaders = [
      'Session ID',
      'Timestamp',
      'Source',
      'Workflow',
      'Stage',
      'Last Step',
      'Name',
      'Phone',
      'Email',
      'Business Name',
      'Business Type / Industry',
      'Role',
      'Location',
      'Website'
    ];

    if (!sheet) {
      sheet = ss.insertSheet(tabName);
      sheet.getRange(1, 1, 1, baseHeaders.length).setValues([baseHeaders]);
      styleHeaderRange_(sheet.getRange(1, 1, 1, baseHeaders.length));
      sheet.setFrozenRows(1);
    }

    var lastCol = Math.max(sheet.getLastColumn(), 1);
    var headers = sheet.getRange(1, 1, 1, lastCol).getValues()[0].map(function (h) {
      return String(h || '').trim();
    });

    // If an empty sheet was manually created, seed base headers
    if (headers.length === 1 && headers[0] === '') {
      sheet.getRange(1, 1, 1, baseHeaders.length).setValues([baseHeaders]);
      styleHeaderRange_(sheet.getRange(1, 1, 1, baseHeaders.length));
      sheet.setFrozenRows(1);
      headers = baseHeaders.slice();
    }

    var profile = data.profile || {};
    var qual = data.qualification || {};
    var answersMap = data.answersMap || {};

    var bizType = String(profile.businessType || '');
    if (bizType === 'WhatsApp Funnel Lead') bizType = '';

    var rowValuesByCol = {
      'Session ID': String(data.sessionId || ''),
      'Timestamp': formatIST_(data.timestamp),
      'Source': String(data.source || (String(data.sessionId || '').indexOf('wa_') === 0 ? 'WhatsApp' : 'Website')),
      'Workflow': String(data.workflowName || tabName),
      'Stage': String(data.stage || ''),
      'Last Step': String(data.lastStep || ''),
      'Name': String(profile.name || ''),
      'Phone': String(profile.phone || ''),
      'Email': String(profile.email || ''),
      'Business Name': String(profile.businessName || ''),
      'Business Type / Industry': bizType,
      'Role': String(profile.designation || ''),
      'Location': String(profile.location || ''),
      'Website': String(profile.website || '')
    };

    // Add readable custom workflow Q&A columns automatically
    Object.keys(answersMap).forEach(function (qLabel) {
      var cleanLabel = String(qLabel || '').trim();
      if (!cleanLabel) return;
      rowValuesByCol[cleanLabel] = String(answersMap[qLabel] || '');
    });

    // Add standard Website Chatbot qualification fields cleanly
    var webQualLabels = {
      revenue_today: 'Monthly Revenue',
      team_size: 'Team Size',
      market_size: 'Market Reach',
      profitability: 'Profit Margin',
      future_revenue: 'Growth Target',
      future_timeline: 'Target Timeline',
      has_strategy: 'Has Strategy',
      marketing_spend: 'Monthly Ad Spend',
      marketing_conversion: 'Conversion & ROI',
      funnel_automated: 'Funnel Automated',
      capabilities_selected: 'Top Priorities',
      appointment_preference: 'Appointment Preference',
      appointment_booked_link_clicked: 'Booking Status'
    };

    Object.keys(qual).forEach(function (k) {
      var val = qual[k];
      if (Array.isArray(val)) val = val.join(', ');
      if (val === null || val === undefined || String(val).trim() === '') return;

      // Avoid duplicating if answersMap already included a WhatsApp workflow question
      if (Object.keys(answersMap).length > 0 && !webQualLabels[k]) return;

      var colTitle = webQualLabels[k] || prettifyKey_(k);
      if (!rowValuesByCol[colTitle]) {
        rowValuesByCol[colTitle] = String(val);
      }
    });

    // Ensure every needed column exists in Row 1 (append new columns automatically!)
    Object.keys(rowValuesByCol).forEach(function (colName) {
      if (headers.indexOf(colName) === -1 && rowValuesByCol[colName] !== '') {
        headers.push(colName);
        var newColCell = sheet.getRange(1, headers.length);
        newColCell.setValue(colName);
        styleHeaderRange_(newColCell);
      }
    });

    // Build header index map
    var headerIndex = {};
    headers.forEach(function (h, i) {
      if (h) headerIndex[h] = i;
    });

    var sid = rowValuesByCol['Session ID'];
    var sidColIdx = headerIndex['Session ID'] !== undefined ? headerIndex['Session ID'] : 0;
    var lastRow = sheet.getLastRow();
    var targetRow = -1;

    if (sid && lastRow >= 2) {
      var sidValues = sheet.getRange(2, sidColIdx + 1, lastRow - 1, 1).getValues();
      for (var r = 0; r < sidValues.length; r++) {
        if (String(sidValues[r][0] || '') === sid) {
          targetRow = r + 2;
          break;
        }
      }
    }

    var rowArr;
    if (targetRow !== -1) {
      rowArr = sheet.getRange(targetRow, 1, 1, headers.length).getValues()[0];
    } else {
      rowArr = new Array(headers.length).fill('');
    }

    headers.forEach(function (colName, idx) {
      if (rowValuesByCol.hasOwnProperty(colName)) {
        var newVal = rowValuesByCol[colName];
        if (newVal !== '' || rowArr[idx] === '') {
          rowArr[idx] = newVal;
        }
      }
    });

    if (targetRow !== -1) {
      sheet.getRange(targetRow, 1, 1, headers.length).setValues([rowArr]);
    } else {
      sheet.appendRow(rowArr);
    }

    return ContentService
      .createTextOutput(JSON.stringify({ ok: true, tab: tabName }))
      .setMimeType(ContentService.MimeType.JSON);
  } catch (err) {
    return ContentService
      .createTextOutput(JSON.stringify({ ok: false, error: String(err) }))
      .setMimeType(ContentService.MimeType.JSON);
  } finally {
    lock.releaseLock();
  }
}

function sanitizeTabName_(name) {
  var cleaned = String(name || 'Website Funnel')
    .replace(/[:\\\/\?\*\[\]]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  if (!cleaned) cleaned = 'Website Funnel';
  return cleaned.length > 95 ? cleaned.slice(0, 95).trim() : cleaned;
}

function prettifyKey_(key) {
  return String(key || '')
    .replace(/_/g, ' ')
    .replace(/\b\w/g, function (c) { return c.toUpperCase(); });
}

function formatIST_(iso) {
  try {
    var d = iso ? new Date(iso) : new Date();
    return Utilities.formatDate(d, 'Asia/Kolkata', 'dd-MMM-yyyy hh:mm:ss a');
  } catch (e) {
    return String(iso || '');
  }
}

function styleHeaderRange_(range) {
  range
    .setBackground('#064e3b')
    .setFontColor('#ffffff')
    .setFontWeight('bold')
    .setWrap(true);
}
