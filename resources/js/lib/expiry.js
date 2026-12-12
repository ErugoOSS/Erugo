import { domData } from '../domData'

// How many days each expiry unit counts as. Months and years are rounded,
// the way the uploader has always counted them.
export const UNIT_DAYS = {
  days: 1,
  weeks: 7,
  months: 30,
  years: 365
}

const DAY_MS = 24 * 60 * 60 * 1000

// The date a share expires if it lasts `value` `unit`s from `from`
export const expiryDateFrom = (value, unit, from = new Date()) =>
  new Date(from.getTime() + Number(value) * UNIT_DAYS[unit] * DAY_MS)

// The most days from today a share may be set to expire, from the admin's
// Maximum Expiry Time setting. null when there's no maximum.
export const maxExpiryDays = () => {
  const days = parseInt(domData().max_expiry_time)
  return Number.isFinite(days) && days > 0 ? days : null
}
