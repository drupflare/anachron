// the date format examples show the clock, so a capture only stands for its UTC day.
export const captureDay = (now: Date = new Date()): string => now.toISOString().slice(0, 10);

export function reusableCapture<T>(raw: string, today: string): Record<string, T> | undefined {
	const saved = JSON.parse(raw) as { day?: string; pages?: Record<string, T> };
	return saved.day === today ? saved.pages : undefined;
}
