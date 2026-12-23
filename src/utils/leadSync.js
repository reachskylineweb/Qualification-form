import { GOOGLE_SCRIPT_URL, GOOGLE_SPREADSHEET_ID } from './otpService';

export const META_PIXEL_ID = '1151686937053289';
export const GA_MEASUREMENT_ID = 'G-NWH3SK1CFY';

/**
 * Safely fire Meta Pixel standard or custom events if fbq is loaded
 */
export function trackMetaPixelEvent(eventName, params = {}, isCustom = false) {
  try {
    if (typeof window !== 'undefined' && typeof window.fbq === 'function') {
      window.fbq(isCustom ? 'trackCustom' : 'track', eventName, params);
    }
  } catch (err) {
    console.warn('Meta Pixel event skipped:', err);
  }
}

/**
 * Safely fire Google Analytics 4 (gtag) events if gtag is loaded
 */
export function trackGAEvent(eventName, params = {}) {
  try {
    if (typeof window !== 'undefined' && typeof window.gtag === 'function') {
      window.gtag('event', eventName, params);
    }
  } catch (err) {
    console.warn('Google Analytics event skipped:', err);
  }
}

function getOrCreateSessionId() {
  try {
    let sid = sessionStorage.getItem('reachskyline_session_id');
    if (!sid) {
      sid = 'rs_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
      sessionStorage.setItem('reachskyline_session_id', sid);
    }
    return sid;
  } catch {
    return 'rs_' + Date.now();
  }
}

/**
 * Real-time lead & step-by-step response tracker.
 * Syncs immediately on Form submission, OTP verification, and every single Chatbot answer
 * so partial/dropped-off leads are captured at the exact question they stopped!
 */
export async function syncLeadData(stage, payload) {
  const timestamp = new Date().toISOString();
  const sessionId = getOrCreateSessionId();
  const record = {
    action: 'UPSERT_LEAD',
    spreadsheetId: GOOGLE_SPREADSHEET_ID,
    source: 'Website',
    workflowName: 'Website Funnel',
    sheetTab: 'Website Funnel',
    sessionId,
    stage,
    lastStep: payload?.lastStep || stage,
    timestamp,
    ...payload,
  };

  // Fire Meta Pixel & Google Analytics (GA4) events for key conversion milestones
  const profile = payload?.profile || {};
  const qualification = payload?.qualification || {};

  if (
    stage === 'FORM_STEP_1_BUSINESS' ||
    stage === 'FORM_STEP_1_BUSINESS_COMPLETED'
  ) {
    trackGAEvent('form_step_1_completed', {
      business_type: profile.businessType || '',
      designation: profile.designation || '',
    });
  } else if (
    stage === 'FORM_SUBMITTED_OTP_SENT' ||
    stage === 'FORM_SUBMITTED_OTP_PENDING'
  ) {
    trackMetaPixelEvent('InitiateCheckout', {
      content_name: 'Onboarding Form Submitted (OTP Pending)',
      business_type: profile.businessType || '',
      designation: profile.designation || '',
    });
    trackGAEvent('form_submitted_otp_pending', {
      business_type: profile.businessType || '',
      designation: profile.designation || '',
    });
  } else if (stage === 'OTP_VERIFIED_ENTERED_CHAT') {
    trackMetaPixelEvent('Lead', {
      content_name: 'WhatsApp OTP Verified Lead',
      business_name: profile.businessName || '',
      business_type: profile.businessType || '',
      designation: profile.designation || '',
    });
    trackGAEvent('generate_lead', {
      business_name: profile.businessName || '',
      business_type: profile.businessType || '',
      designation: profile.designation || '',
    });
  } else if (stage === 'COMPLETED') {
    trackMetaPixelEvent('CompleteRegistration', {
      content_name: 'Qualification Chat Completed',
      business_name: profile.businessName || '',
      business_type: profile.businessType || '',
      monthly_revenue: qualification.monthly_revenue || '',
      marketing_spend: qualification.marketing_spend || '',
      appointment_preference: qualification.appointment_preference || '',
    });
    trackMetaPixelEvent('Schedule', {
      content_name: '1-on-1 Discovery Session',
      appointment_preference: qualification.appointment_preference || '',
      monthly_revenue: qualification.monthly_revenue || '',
      marketing_spend: qualification.marketing_spend || '',
    });
    trackGAEvent('qualification_completed', {
      business_name: profile.businessName || '',
      business_type: profile.businessType || '',
      monthly_revenue: qualification.monthly_revenue || '',
      marketing_spend: qualification.marketing_spend || '',
      appointment_preference: qualification.appointment_preference || '',
    });
  } else if (stage && stage.startsWith('CHAT_STEP_')) {
    trackMetaPixelEvent(
      'QualificationStep',
      {
        step: stage,
        last_step: payload?.lastStep || stage,
      },
      true
    );
    trackGAEvent('qualification_step', {
      step: stage,
      last_step: payload?.lastStep || stage,
    });
  }

  try {
    const existing = JSON.parse(localStorage.getItem('reachskyline_leads') || '[]');
    existing.push(record);
    localStorage.setItem('reachskyline_leads', JSON.stringify(existing));
    localStorage.setItem('reachskyline_latest_lead', JSON.stringify(record));
  } catch (e) {
    console.warn('Local storage save skipped:', e);
  }

  try {
    await fetch(GOOGLE_SCRIPT_URL, {
      method: 'POST',
      mode: 'no-cors',
      keepalive: true,
      headers: { 'Content-Type': 'text/plain;charset=utf-8' },
      body: JSON.stringify(record),
    });
    return { ok: true, mode: 'webhook', record };
  } catch (error) {
    console.error('Webhook sync error:', error);
    return { ok: false, mode: 'webhook_error', error, record };
  }
}

/**
 * Reliable background beacon used when the user closes/switches tab mid-form
 * so even partial details typed into the active input are captured in Google Sheets.
 */
export function syncLeadBeacon(stage, payload) {
  try {
    const record = {
      action: 'UPSERT_LEAD',
      spreadsheetId: GOOGLE_SPREADSHEET_ID,
      source: 'Website',
      workflowName: 'Website Funnel',
      sheetTab: 'Website Funnel',
      sessionId: getOrCreateSessionId(),
      stage,
      lastStep: payload?.lastStep || stage,
      timestamp: new Date().toISOString(),
      ...payload,
    };
    const body = JSON.stringify(record);
    if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
      const blob = new Blob([body], { type: 'text/plain;charset=utf-8' });
      navigator.sendBeacon(GOOGLE_SCRIPT_URL, blob);
    } else {
      fetch(GOOGLE_SCRIPT_URL, {
        method: 'POST',
        mode: 'no-cors',
        keepalive: true,
        headers: { 'Content-Type': 'text/plain;charset=utf-8' },
        body,
      }).catch(() => {});
    }
  } catch {
    // ignore beacon errors on unload
  }
}
