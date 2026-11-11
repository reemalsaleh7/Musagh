export type DemoErrorCode =
  | "NO_RATE"
  | "RATE_UNAVAILABLE"
  | "DISCOUNT_EXCEEDS_SUBTOTAL"
  | "DISCOUNT_NEEDS_APPROVAL"
  | "APPROVAL_MISMATCH"
  | "ITEM_NOT_FOUND"
  | "ITEM_NOT_AVAILABLE"
  | "ITEM_WRONG_BRANCH"
  | "DUPLICATE_ITEM"
  | "EMPTY_SALE"
  | "PAYMENT_REF_REQUIRED"
  | "FORBIDDEN"
  | "SAME_BRANCH"
  | "TRANSFER_NOT_PENDING"
  | "RETURN_WINDOW_EXPIRED"
  | "RETURN_EXISTS"
  | "ALREADY_REFUNDED"
  | "RETURN_NOT_APPROVED"
  | "REASON_REQUIRED"
  | "NOT_FOUND"
  | "VALIDATION"
  | "SESSION_EXPIRED";

export class DemoError extends Error {
  code: DemoErrorCode;
  constructor(code: DemoErrorCode, message?: string) {
    super(message ?? code);
    this.code = code;
  }
}
