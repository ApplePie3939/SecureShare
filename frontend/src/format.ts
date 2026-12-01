const dateTime = new Intl.DateTimeFormat('ja-JP', { dateStyle: 'medium', timeStyle: 'short' });

export function date(value: string): string {
  return dateTime.format(new Date(value));
}

export function bytes(value: number): string {
  if (value < 1024) return value + ' B';
  if (value < 1024 ** 2) return String(Math.round(value / 102.4) / 10) + ' KiB';
  if (value < 1024 ** 3) return String(Math.round(value * 10 / 1024 ** 2) / 10) + ' MiB';
  return String(Math.round(value * 10 / 1024 ** 3) / 10) + ' GiB';
}
