export type PublicTrackingStatus =
  | "pending_confirmation"
  | "confirmed"
  | "preparing"
  | "ready"
  | "completed"
  | "cancelled"
  | "unknown"

export type NormalizedTrackingStatus = {
  status: PublicTrackingStatus
  label: string
  terminal: boolean
}

const STATUS_MAP: Record<string, NormalizedTrackingStatus> = {
  pending: { status: "pending_confirmation", label: "Pending Confirmation", terminal: false },
  new: { status: "pending_confirmation", label: "Pending Confirmation", terminal: false },
  pending_confirmation: { status: "pending_confirmation", label: "Pending Confirmation", terminal: false },
  order_placed: { status: "pending_confirmation", label: "Pending Confirmation", terminal: false },
  confirmed: { status: "confirmed", label: "Confirmed", terminal: false },
  preparing: { status: "preparing", label: "Preparing", terminal: false },
  ready: { status: "ready", label: "Ready", terminal: false },
  completed: { status: "completed", label: "Completed", terminal: true },
  delivered: { status: "completed", label: "Completed", terminal: true },
  cancelled: { status: "cancelled", label: "Order Cancelled", terminal: true },
}

export function normalizeTrackingStatus(status?: string | null): NormalizedTrackingStatus {
  return STATUS_MAP[String(status ?? "").toLowerCase()] ?? {
    status: "unknown",
    label: "Order Status Unavailable",
    terminal: true,
  }
}
