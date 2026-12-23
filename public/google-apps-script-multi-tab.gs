/**
 * Reach Skyline — Multi-Tab Sheet Sync + In-Chat Google Calendar Slot Booker
 * (1-Time Setup Forever!)
 *
 * Features:
 * 1. Website Funnel leads -> saved in "Website Funnel" tab.
 * 2. Each WhatsApp workflow -> automatically gets its own "WA - <Workflow Name>" tab
 *    with ONLY clean base columns + that workflow's exact questions (auto-synced when saved!).
 * 3. Reads your REAL Google Calendar free slots (skipping busy/booked events) and books
 *    appointments directly onto Google Calendar from inside WhatsApp chat!
 *
 * Setup / Update (1 time):
 * 1. Open Google Sheet -> Extensions -> Apps Script -> paste this entire file -> Save.
 * 2. Run any function once (or Deploy) to grant Google Calendar permission if prompted.
 * 3. Deploy -> Manage deployments -> Edit (pencil) -> Version: "New version" -> Deploy.
 *    (Wait: after deploying, test opening your Exec URL in browser with ?action=GET_CALENDAR_SLOTS
 *     — it should show JSON with your free dates & slots!)
 */

// ==================== CALENDAR SCHEDULE CONFIG ====================
// Customize your available consultation days & hours (IST / Calendar timezone):
var CAL_DAYS_AHEAD = 14;          // Show next 14 calendar days
var CAL_WORK_DAYS = [1, 2, 3, 4, 5]; // 1=Mon .. 5=Fri (Sat & Sun closed, matching your calendar)
var CAL_SLOT_HOURS = [10, 11, 12, 14, 15, 16, 17, 18]; // Available slot start hours (24h format)
var CAL_SLOT_DURATION_MINS = 30;  // 30-min appointments (matching your Google Calendar)
var CAL_TIMEZONE = 'Asia/Kolkata';
var DEFAULT_SPREADSHEET_ID = '1tdxmeLZjeWG3aIy5F-CHLvD9POtc2SZC43u-iCQJRpE'; // BD-LEADS fallback if standalone

function getTargetSpreadsheet_(data) {
  if (data && data.spreadsheetId && String(data.spreadsheetId).trim() !== '') {
    return SpreadsheetApp.openById(String(data.spreadsheetId).trim());
  }
  var active = SpreadsheetApp.getActiveSpreadsheet();
  if (active) return active;
  return SpreadsheetApp.openById(DEFAULT_SPREADSHEET_ID);
}

// ==================== PERMISSION TEST HELPER (RUN THIS ONCE!) ====================
function authorizeCalendar() {
  var cal = CalendarApp.getDefaultCalendar();
  var calName = cal.getName();
  var sheetName = getTargetSpreadsheet_(null).getName();
  var mailQuota = MailApp.getRemainingDailyQuota();
  var apiOk = (typeof Calendar !== 'undefined' && Calendar.Events);
  Logger.log('Sheet OK: ' + sheetName + ' | Calendar OK: ' + calName + ' | Google Calendar API (Meet) enabled: ' + apiOk + ' | Daily Email Quota: ' + mailQuota);
  return { ok: true, sheet: sheetName, calendar: calName, meetApiEnabled: !!apiOk, mailQuota: mailQuota };
}

// ==================== HTTP HANDLERS ====================

function doGet(e) {
  try {
    var action = (e && e.parameter && e.parameter.action) ? String(e.parameter.action) : '';
    var calId = (e && e.parameter && e.parameter.calendarId) ? String(e.parameter.calendarId).trim() : '';
    if (action === 'GET_CALENDAR_SLOTS') {
      return jsonOut_(getAvailableCalendarSlots_(calId));
    }
    if (action === 'PING_STATUS') {
      var sheetIdParam = (e && e.parameter && e.parameter.spreadsheetId) ? String(e.parameter.spreadsheetId).trim() : '';
      var cal = getTargetCalendar_(calId);
      var apiOk = (typeof Calendar !== 'undefined' && Calendar.Events);
      return jsonOut_({
        ok: true,
        sheet: getTargetSpreadsheet_(sheetIdParam ? { spreadsheetId: sheetIdParam } : null).getName(),
        calendar: cal ? cal.getName() : 'Default',
        meetApiEnabled: !!apiOk,
        mailQuota: MailApp.getRemainingDailyQuota()
      });
    }
    return jsonOut_({ ok: true, service: 'Reach Skyline Sheet, Calendar, Meet & Email API Ready' });
  } catch (err) {
    return jsonOut_({ ok: false, error: String(err) });
  }
}

function doPost(e) {
  var lock = LockService.getScriptLock();
  lock.waitLock(15000);

  try {
    var raw = (e && e.postData && e.postData.contents) ? e.postData.contents : '{}';
    var data = JSON.parse(raw);
    var action = String(data.action || 'UPSERT_LEAD');

    if (action === 'SEND_EMAIL') {
      return jsonOut_(sendEmailViaGoogle_(data));
    }

    if (action === 'BOOK_CALENDAR_SLOT') {
      return jsonOut_(bookCalendarSlot_(data));
    }

    if (action === 'SYNC_WORKFLOW_SCHEMA') {
      return jsonOut_(syncWorkflowSchema_(data));
    }

    return jsonOut_(upsertLeadRow_(data));
  } catch (err) {
    return jsonOut_({ ok: false, error: String(err) });
  } finally {
    lock.releaseLock();
  }
}

// ==================== DIRECT GOOGLE PRIMARY-INBOX EMAIL SENDER (0% SPAM) ====================

function sendEmailViaGoogle_(data) {
  var to = String(data.to || '').trim();
  if (!to || to.indexOf('@') === -1) {
    return { ok: false, error: 'Valid recipient email is required' };
  }
  var mailOpts = {
    to: to,
    subject: String(data.subject || 'Booking Notification'),
    body: String(data.plainBody || 'Please view this email in an HTML-capable email client.'),
    htmlBody: String(data.htmlBody || data.plainBody || ''),
    name: String(data.fromName || 'ReachSkyline Booking')
  };
  if (data.replyTo && String(data.replyTo).indexOf('@') !== -1) {
    mailOpts.replyTo = String(data.replyTo).trim();
  }
  MailApp.sendEmail(mailOpts);
  return {
    ok: true,
    emailSent: true,
    quotaLeft: MailApp.getRemainingDailyQuota()
  };
}

// ==================== GOOGLE CALENDAR SLOTS & BOOKING (IST TIMEZONE-SAFE) ====================

function pad2_(n) {
  return (n < 10 ? '0' : '') + n;
}

function getTargetCalendar_(calendarId) {
  if (calendarId && calendarId.indexOf('@') !== -1) {
    var found = CalendarApp.getCalendarById(calendarId);
    if (found) return found;
  }
  return CalendarApp.getDefaultCalendar();
}

function getAvailableCalendarSlots_(calendarId) {
  var cal = getTargetCalendar_(calendarId);
  var now = new Date();
  var minStartMs = now.getTime() + (60 * 60 * 1000); // At least 1 hour notice from now
  var todayIstStr = Utilities.formatDate(now, CAL_TIMEZONE, 'yyyy-MM-dd');
  var baseMidnightIst = new Date(todayIstStr + 'T00:00:00+05:30');
  var daysOut = [];

  for (var offset = 0; offset < CAL_DAYS_AHEAD && daysOut.length < 9; offset++) {
    var cursorDate = new Date(baseMidnightIst.getTime() + (offset * 24 * 60 * 60 * 1000));
    var dateStr = Utilities.formatDate(cursorDate, CAL_TIMEZONE, 'yyyy-MM-dd');
    var isoDow = parseInt(Utilities.formatDate(cursorDate, CAL_TIMEZONE, 'u'), 10); // 1=Mon .. 7=Sun
    var jsDow = (isoDow === 7) ? 0 : isoDow;
    if (CAL_WORK_DAYS.indexOf(jsDow) === -1) continue;

    var dayStart = new Date(dateStr + 'T00:00:00+05:30');
    var dayEnd = new Date(dateStr + 'T23:59:59+05:30');
    var events = cal.getEvents(dayStart, dayEnd);

    var freeSlots = [];
    for (var i = 0; i < CAL_SLOT_HOURS.length; i++) {
      var hr = CAL_SLOT_HOURS[i];
      var slotStart = new Date(dateStr + 'T' + pad2_(hr) + ':00:00+05:30');
      var slotEnd = new Date(slotStart.getTime() + CAL_SLOT_DURATION_MINS * 60 * 1000);

      if (slotStart.getTime() < minStartMs) continue;

      var isBusy = false;
      for (var j = 0; j < events.length; j++) {
        var ev = events[j];
        var evStart = ev.getStartTime().getTime();
        var evEnd = ev.getEndTime().getTime();
        if (slotStart.getTime() < evEnd && slotEnd.getTime() > evStart) {
          isBusy = true;
          break;
        }
      }

      if (!isBusy) {
        freeSlots.push({
          id: Utilities.formatDate(slotStart, CAL_TIMEZONE, 'yyyy-MM-dd_HHmm'),
          label: Utilities.formatDate(slotStart, CAL_TIMEZONE, 'hh:mm a'),
          isoStart: slotStart.toISOString(),
          isoEnd: slotEnd.toISOString()
        });
      }
    }

    if (freeSlots.length > 0) {
      var prefix = offset === 0 ? 'Today • ' : (offset === 1 ? 'Tomorrow • ' : '');
      var shortDate = Utilities.formatDate(dayStart, CAL_TIMEZONE, 'EEE, dd MMM');
      daysOut.push({
        dateKey: dateStr,
        label: prefix + shortDate,
        displayDate: Utilities.formatDate(dayStart, CAL_TIMEZONE, 'EEE, dd MMM yyyy'),
        slots: freeSlots
      });
    }
  }

  return { ok: true, timezone: CAL_TIMEZONE, calendar: cal.getName(), days: daysOut };
}

function bookCalendarSlot_(data) {
  var targetCalEmail = (data.calendarId && String(data.calendarId).indexOf('@') !== -1) ? String(data.calendarId).trim() : '';
  var cal = getTargetCalendar_(targetCalEmail);
  var apiCalTarget = targetCalEmail || 'primary';
  var slotStart = new Date(data.isoStart);
  var slotEnd = data.isoEnd ? new Date(data.isoEnd) : new Date(slotStart.getTime() + CAL_SLOT_DURATION_MINS * 60 * 1000);

  if (isNaN(slotStart.getTime())) {
    return { ok: false, error: 'Invalid slot time' };
  }

  // Re-check for race conditions
  var conflicts = cal.getEvents(slotStart, slotEnd);
  if (conflicts && conflicts.length > 0) {
    return { ok: false, error: 'slot_taken', message: 'This slot was just booked. Please pick another time.' };
  }

  var custName = String(data.name || 'WhatsApp Lead');
  var custPhone = String(data.phone || '');
  var industry = String(data.industry || '');
  var wfName = String(data.workflowName || 'Qualification Funnel');

  var title = '1-on-1 Discovery Meet: ' + custName + (industry ? ' (' + industry + ')' : '');
  var desc = [
    'Booked directly via WhatsApp Booking Funnel',
    'Workflow: ' + wfName,
    'Customer: ' + custName,
    'Phone / WhatsApp: +' + custPhone,
    industry ? ('Industry: ' + industry) : '',
    data.email ? ('Email: ' + data.email) : ''
  ].filter(Boolean).join('\n');

  var eventId = '';
  var meetLink = '';

  // Automatically generate a Google Meet link if "Google Calendar API" service is enabled in Apps Script
  try {
    if (typeof Calendar !== 'undefined' && Calendar.Events && Calendar.Events.insert) {
      var eventResource = {
        summary: title,
        description: desc,
        start: { dateTime: slotStart.toISOString(), timeZone: CAL_TIMEZONE },
        end: { dateTime: slotEnd.toISOString(), timeZone: CAL_TIMEZONE },
        conferenceData: {
          createRequest: {
            requestId: 'rs_' + Date.now() + '_' + Math.floor(Math.random() * 100000),
            conferenceSolutionKey: { type: 'hangoutsMeet' }
          }
        }
      };
      if (data.email && String(data.email).indexOf('@') !== -1) {
        eventResource.attendees = [{ email: String(data.email) }];
      }
      var created = Calendar.Events.insert(eventResource, apiCalTarget, { conferenceDataVersion: 1 });
      eventId = created.id || '';
      meetLink = created.hangoutLink || '';
      if (!meetLink && created.conferenceData && created.conferenceData.entryPoints) {
        for (var ep = 0; ep < created.conferenceData.entryPoints.length; ep++) {
          if (created.conferenceData.entryPoints[ep].entryPointType === 'video') {
            meetLink = created.conferenceData.entryPoints[ep].uri || '';
            break;
          }
        }
      }
    }
  } catch (calApiErr) {
    eventId = '';
    meetLink = '';
  }

  // Fallback to standard CalendarApp if Advanced Calendar API is not yet toggled on
  if (!eventId) {
    var opts = { description: desc };
    if (data.email && String(data.email).indexOf('@') !== -1) {
      opts.guests = String(data.email);
      opts.sendInvites = true;
    }
    var ev = cal.createEvent(title, slotStart, slotEnd, opts);
    eventId = ev.getId();
  }

  return {
    ok: true,
    eventId: eventId,
    meetLink: meetLink,
    slotLabel: Utilities.formatDate(slotStart, CAL_TIMEZONE, 'EEE, dd MMM • hh:mm a') + ' IST'
  };
}

// ==================== MULTI-TAB LEAD UPSERT & SCHEMA SYNC ====================

function getBaseHeadersForSource_(isWhatsApp) {
  if (isWhatsApp) {
    return [
      'Session ID',
      'Timestamp',
      'Source',
      'Stage',
      'Last Step',
      'Name',
      'Phone'
    ];
  }
  return [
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
}

function syncWorkflowSchema_(data) {
  var ss = getTargetSpreadsheet_(data);
  var tabName = sanitizeTabName_(data.sheetTab || data.workflowName || 'WA - Workflow');
  var qHeaders = Array.isArray(data.questionHeaders) ? data.questionHeaders.map(function (h) {
    return String(h || '').trim();
  }).filter(Boolean) : [];

  var desiredHeaders = getBaseHeadersForSource_(true);
  qHeaders.forEach(function (qh) {
    if (desiredHeaders.indexOf(qh) === -1) desiredHeaders.push(qh);
  });

  var sheet = ss.getSheetByName(tabName);
  if (!sheet) {
    sheet = ss.insertSheet(tabName);
    sheet.getRange(1, 1, 1, desiredHeaders.length).setValues([desiredHeaders]);
    styleHeaderRange_(sheet.getRange(1, 1, 1, desiredHeaders.length));
    sheet.setFrozenRows(1);
    return { ok: true, created: true, tab: tabName };
  }

  var lastCol = Math.max(sheet.getLastColumn(), 1);
  var lastRow = sheet.getLastRow();
  var existingHeaders = sheet.getRange(1, 1, 1, lastCol).getValues()[0].map(function (h) {
    return String(h || '').trim();
  });

  // Remove columns not in desiredHeaders ONLY if all customer rows in that column are blank
  for (var c = existingHeaders.length - 1; c >= 0; c--) {
    var colName = existingHeaders[c];
    if (!colName) continue;
    if (desiredHeaders.indexOf(colName) === -1) {
      var hasData = false;
      if (lastRow >= 2) {
        var colVals = sheet.getRange(2, c + 1, lastRow - 1, 1).getValues();
        for (var r = 0; r < colVals.length; r++) {
          if (String(colVals[r][0] || '').trim() !== '') {
            hasData = true;
            break;
          }
        }
      }
      if (!hasData) {
        sheet.deleteColumn(c + 1);
        existingHeaders.splice(c, 1);
      }
    }
  }

  // Append any missing desired headers
  desiredHeaders.forEach(function (dh) {
    if (existingHeaders.indexOf(dh) === -1) {
      existingHeaders.push(dh);
      var cell = sheet.getRange(1, existingHeaders.length);
      cell.setValue(dh);
      styleHeaderRange_(cell);
    }
  });

  return { ok: true, synced: true, tab: tabName };
}

function upsertLeadRow_(data) {
  var ss = getTargetSpreadsheet_(data);
  var tabName = sanitizeTabName_(data.sheetTab || data.workflowName || 'Website Funnel');
  var isWhatsApp = String(data.source || '').toLowerCase() === 'whatsapp' || tabName.indexOf('WA - ') === 0;
  var baseHeaders = getBaseHeadersForSource_(isWhatsApp);

  var wfHeaders = Array.isArray(data.workflowHeaders) ? data.workflowHeaders.map(function (h) {
    return String(h || '').trim();
  }).filter(Boolean) : [];

  var sheet = ss.getSheetByName(tabName);
  if (!sheet) {
    var initHeaders = baseHeaders.slice();
    wfHeaders.forEach(function (wh) {
      if (initHeaders.indexOf(wh) === -1) initHeaders.push(wh);
    });
    sheet = ss.insertSheet(tabName);
    sheet.getRange(1, 1, 1, initHeaders.length).setValues([initHeaders]);
    styleHeaderRange_(sheet.getRange(1, 1, 1, initHeaders.length));
    sheet.setFrozenRows(1);
  }

  var lastCol = Math.max(sheet.getLastColumn(), 1);
  var headers = sheet.getRange(1, 1, 1, lastCol).getValues()[0].map(function (h) {
    return String(h || '').trim();
  });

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
    'Source': String(data.source || (isWhatsApp ? 'WhatsApp' : 'Website')),
    'Workflow': String(data.workflowName || tabName),
    'Stage': String(data.stage || ''),
    'Last Step': String(data.lastStep || ''),
    'Name': String(profile.name || ''),
    'Phone': String(profile.phone || '')
  };

  if (!isWhatsApp) {
    rowValuesByCol['Email'] = String(profile.email || '');
    rowValuesByCol['Business Name'] = String(profile.businessName || '');
    rowValuesByCol['Business Type / Industry'] = bizType;
    rowValuesByCol['Role'] = String(profile.designation || '');
    rowValuesByCol['Location'] = String(profile.location || '');
    rowValuesByCol['Website'] = String(profile.website || '');
  }

  // Exact workflow question columns
  Object.keys(answersMap).forEach(function (qLabel) {
    var cleanLabel = String(qLabel || '').trim();
    if (!cleanLabel) return;
    rowValuesByCol[cleanLabel] = String(answersMap[qLabel] || '');
  });

  // Website Chatbot fallback columns
  if (!isWhatsApp) {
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
      var colTitle = webQualLabels[k] || prettifyKey_(k);
      if (!rowValuesByCol[colTitle]) {
        rowValuesByCol[colTitle] = String(val);
      }
    });
  }

  // Ensure all workflow headers + answered columns exist in Row 1
  wfHeaders.forEach(function (wh) {
    if (headers.indexOf(wh) === -1) {
      headers.push(wh);
      var wfCell = sheet.getRange(1, headers.length);
      wfCell.setValue(wh);
      styleHeaderRange_(wfCell);
    }
  });

  Object.keys(rowValuesByCol).forEach(function (colName) {
    if (headers.indexOf(colName) === -1 && rowValuesByCol[colName] !== '') {
      headers.push(colName);
      var newColCell = sheet.getRange(1, headers.length);
      newColCell.setValue(colName);
      styleHeaderRange_(newColCell);
    }
  });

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

  var rowArr = (targetRow !== -1)
    ? sheet.getRange(targetRow, 1, 1, headers.length).getValues()[0]
    : new Array(headers.length).fill('');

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

  return { ok: true, tab: tabName };
}

function jsonOut_(obj) {
  return ContentService
    .createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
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
    return Utilities.formatDate(d, CAL_TIMEZONE, 'dd-MMM-yyyy hh:mm:ss a');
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
