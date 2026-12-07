import { domData } from '../domData.js'

// The address share links start with. Admins can set one under Settings >
// System > Shares (share_url_base), for people who upload over a LAN address
// or serve shares from another domain than the app (#212). The server puts it
// in the page; an admin who changes it gets it updated by setShareLinkBase().
// Empty means "the address this page is open on", as before.

let saved = null

const tidy = (value) => (typeof value === 'string' ? value.trim().replace(/\/+$/, '') : '')

// The configured address, or '' when none is set.
export const configuredShareLinkBase = () => {
  if (saved !== null) return saved
  try {
    return tidy(domData().share_url_base)
  } catch {
    return ''
  }
}

// Called after the admin saves settings, so this tab uses the new value.
export const setShareLinkBase = (value) => {
  saved = tidy(value)
}

// The address to put in front of /shares/<id>: the configured one, otherwise
// the given origin (the site root of this page).
export const shareLinkBase = (origin = window.location.origin) => {
  return configuredShareLinkBase() || tidy(origin)
}

// Same rules as the server (App\Support\ShareLinks): empty, or a full http(s)
// address without ?query, #fragment or user:password@.
export const isValidShareLinkBase = (value) => {
  const tidied = tidy(value)
  if (tidied === '') return true
  if (/[?#\s]/.test(tidied)) return false
  try {
    const url = new URL(tidied)
    return ['http:', 'https:'].includes(url.protocol) && url.hostname !== '' && !url.username && !url.password
  } catch {
    return false
  }
}
