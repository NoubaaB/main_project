import axios from 'axios';

/**
 * Copy text reliably across HTTPS, HTTP LAN origins, and Vuetify overlays.
 */
export async function copyTextReliable(text, containerEl = null) {
  if (!text) return false;
  try {
    if (typeof navigator !== 'undefined' && navigator?.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch (e) {
    // Fallback below for non-HTTPS origins or restricted permissions
  }

  if (typeof document === 'undefined') return false;

  let host = document.body;
  let ta = null;
  try {
    const activeOverlay =
      document.activeElement && typeof document.activeElement.closest === 'function'
        ? document.activeElement.closest('.v-overlay__content')
        : null;
    host = containerEl || activeOverlay || document.body;
    ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.top = '0';
    ta.style.left = '0';
    ta.style.width = '1px';
    ta.style.height = '1px';
    ta.style.opacity = '0';
    ta.style.pointerEvents = 'none';
    host.appendChild(ta);
    ta.focus({ preventScroll: true });
    ta.select();
    ta.setSelectionRange(0, text.length);
    return document.execCommand('copy');
  } catch (e) {
    return false;
  } finally {
    if (ta && ta.parentNode) {
      ta.parentNode.removeChild(ta);
    }
  }
}

/**
 * Request a single-use manual password recovery link for a user and immediately copy it.
 */
export async function requestManualRecoveryLink(userId, locale = 'en') {
  const res = await axios.post(`/api/admin/users/${userId}/generate-reset-link`, {
    locale: ['en', 'fr', 'es'].includes(String(locale || '').toLowerCase()) ? String(locale).toLowerCase() : 'en',
  });
  const data = res.data || {};
  const resetUrl = String(data.reset_url || '').trim();
  const copied = resetUrl ? await copyTextReliable(resetUrl) : false;

  return {
    ...data,
    reset_url: resetUrl,
    copied,
  };
}
