/**
 * Sends an event to Google Tag Manager (for Google Ads conversions / GA4), e.g. after a form was sent.
 * Without cookie consent GTM isn't loaded, there is no dataLayer and the event is dropped.
 */
export function track(event: string, params: Record<string, string | number> = {}) {
  window.dataLayer?.push({ event, ...params });
}
