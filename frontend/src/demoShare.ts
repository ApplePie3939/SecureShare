export const sampleToken = 'demo-sample';

export function demoShareUrl(token: string): string {
  const url = new URL(import.meta.env.BASE_URL, window.location.origin);
  url.hash = '/s/' + token;
  return url.toString();
}
