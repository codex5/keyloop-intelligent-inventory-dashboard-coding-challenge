export const ACTION_STATUSES = [
  'UNDER_REVIEW',
  'PRICE_REDUCTION_PLANNED',
  'PROMOTION_PLANNED',
  'TRANSFER_TO_BRANCH',
  'SEND_TO_AUCTION',
  'WHOLESALE',
  'NO_ACTION_REQUIRED',
]

/** "PRICE_REDUCTION_PLANNED" -> "Price reduction planned" */
export function label(value) {
  if (!value) return ''
  const s = value.replaceAll('_', ' ').toLowerCase()
  return s.charAt(0).toUpperCase() + s.slice(1)
}

const gbp = new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'GBP', maximumFractionDigits: 0 })
export const money = (n) => gbp.format(n)
