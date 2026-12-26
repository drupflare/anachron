/** A conversion refusal; `code` is stable and `detail` names the statement when there is one. */
export class ConvertError extends Error {
	override readonly name = 'ConvertError';
	readonly code: string;
	readonly detail: Record<string, unknown> | undefined;

	constructor(
		code: string,
		message: string,
		init: { stage?: string; detail?: Record<string, unknown> } = {}
	) {
		super(message);
		this.code = code;
		this.detail = init.detail;
	}
}
