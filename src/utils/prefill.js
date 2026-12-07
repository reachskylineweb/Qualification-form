import { DESIGNATION_OPTIONS, INDIA_BUSINESS_TYPES } from './formOptions';

const SAVED_PROFILE_KEY = 'reachskyline_saved_profile';

const FREE_EMAIL_DOMAINS = new Set([
  'gmail.com',
  'googlemail.com',
  'yahoo.com',
  'yahoo.co.in',
  'ymail.com',
  'outlook.com',
  'hotmail.com',
  'live.com',
  'msn.com',
  'icloud.com',
  'me.com',
  'mac.com',
  'proton.me',
  'protonmail.com',
  'rediffmail.com',
  'aol.com',
  'zoho.com',
  'zohomail.in',
]);

/**
 * Extracts a clean website URL (e.g. https://company.com) from a business email address.
 * Returns empty string for personal email providers like Gmail, Yahoo, Outlook, etc.
 */
export function extractWebsiteFromEmail(email) {
  if (!email || !email.includes('@')) return '';
  const domain = email.trim().toLowerCase().split('@')[1];
  if (!domain || !domain.includes('.') || FREE_EMAIL_DOMAINS.has(domain)) {
    return '';
  }
  return `https://${domain}`;
}

function matchOptionOrOther(rawVal, optionsList) {
  if (!rawVal) return { selected: '', custom: '' };
  const trimmed = rawVal.trim();
  const exact = optionsList.find(
    (opt) => opt.toLowerCase() === trimmed.toLowerCase()
  );
  if (exact) {
    return { selected: exact, custom: '' };
  }
  return { selected: 'Others', custom: trimmed };
}

function getParam(params, keys) {
  for (const key of keys) {
    const val = params.get(key);
    if (val && val.trim()) return val.trim();
  }
  return '';
}

/**
 * Reads URL query parameters for 0-click pre-fill.
 * Example: ?name=Karthik&email=karthik@abc.com&phone=9876543210&company=ABC
 */
export function getUrlPrefillData() {
  if (typeof window === 'undefined') return {};
  try {
    const params = new URLSearchParams(window.location.search);
    const name = getParam(params, ['name', 'full_name', 'fullname']);
    const email = getParam(params, ['email', 'email_address']);
    const phone = getParam(params, ['phone', 'whatsapp', 'mobile', 'tel']);
    const businessName = getParam(params, [
      'company',
      'business',
      'business_name',
      'businessName',
      'org',
      'organization',
    ]);
    const rawDesignation = getParam(params, ['designation', 'role', 'title']);
    const rawBusinessType = getParam(params, [
      'businessType',
      'business_type',
      'industry',
      'category',
    ]);
    const website =
      getParam(params, ['website', 'web', 'url']) ||
      extractWebsiteFromEmail(email);
    const location = getParam(params, ['location', 'city']);
    const socialLink = getParam(params, [
      'social',
      'social_link',
      'socialLink',
      'instagram',
      'linkedin',
    ]);

    const designationMatch = matchOptionOrOther(
      rawDesignation,
      DESIGNATION_OPTIONS
    );
    const businessTypeMatch = matchOptionOrOther(
      rawBusinessType,
      INDIA_BUSINESS_TYPES
    );

    const result = {};
    if (name) result.name = name;
    if (email) result.email = email;
    if (phone) result.phone = phone;
    if (businessName) result.businessName = businessName;
    if (designationMatch.selected) {
      result.designation = designationMatch.selected;
      if (designationMatch.custom) {
        result.customDesignation = designationMatch.custom;
      }
    }
    if (businessTypeMatch.selected) {
      result.businessType = businessTypeMatch.selected;
      if (businessTypeMatch.custom) {
        result.customBusinessType = businessTypeMatch.custom;
      }
    }
    if (website) result.website = website;
    if (location) result.location = location;
    if (socialLink) result.socialLink = socialLink;

    return result;
  } catch {
    return {};
  }
}

export function getSavedProfile() {
  if (typeof window === 'undefined') return {};
  try {
    const raw = localStorage.getItem(SAVED_PROFILE_KEY);
    if (!raw) return {};
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

export function saveProfileForAutofill(data) {
  if (typeof window === 'undefined' || !data) return;
  try {
    const toSave = {
      name: data.name || '',
      designation: data.designation || '',
      customDesignation: data.customDesignation || '',
      businessName: data.businessName || '',
      businessType: data.businessType || '',
      customBusinessType: data.customBusinessType || '',
      phone: data.phone || '',
      email: data.email || '',
      location: data.location || '',
      website: data.website || '',
      socialLink: data.socialLink || '',
    };
    localStorage.setItem(SAVED_PROFILE_KEY, JSON.stringify(toSave));
  } catch {
    // ignore storage errors
  }
}

/**
 * Merges initialData > URL params > saved returning-visitor profile
 */
export function buildInitialFormData(initialData) {
  const saved = getSavedProfile();
  const urlData = getUrlPrefillData();
  const merged = {
    name: '',
    designation: '',
    customDesignation: '',
    businessName: '',
    businessType: '',
    customBusinessType: '',
    phone: '',
    email: '',
    location: '',
    website: '',
    socialLink: '',
    ...saved,
    ...urlData,
  };

  if (initialData) {
    Object.keys(merged).forEach((key) => {
      if (initialData[key]) {
        merged[key] = initialData[key];
      }
    });
  }

  return merged;
}
