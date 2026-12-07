// Google Identity Services (Google One Tap + Continue with Google)
// Paste your free Google Cloud OAuth 2.0 Web Client ID below (or set VITE_GOOGLE_CLIENT_ID in .env)
export const GOOGLE_CLIENT_ID =
  import.meta.env.VITE_GOOGLE_CLIENT_ID ||
  '942951812686-0f3ukssi9bo0m0o15jb2v0qod0981ar9.apps.googleusercontent.com';

/**
 * Safely decodes the JWT credential returned by Google Identity Services
 * to extract the user's verified name, email, and profile picture.
 */
export function decodeGoogleJwt(token) {
  try {
    const parts = token.split('.');
    if (parts.length < 2) return null;
    const base64Url = parts[1];
    const base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
    const padded = base64.padEnd(base64.length + ((4 - (base64.length % 4)) % 4), '=');
    const jsonPayload = decodeURIComponent(
      atob(padded)
        .split('')
        .map((c) => '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2))
        .join('')
    );
    return JSON.parse(jsonPayload);
  } catch (err) {
    console.warn('Could not decode Google credential:', err);
    return null;
  }
}
