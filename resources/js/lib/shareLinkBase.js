import { domData } from '../domData.js'

// The address share links start with. Admins can set one under Settings >
// System > Shares (share_url_base), for people who upload over a LAN address
// or serve shares from another domain than the app (#212). The server puts it
// in the page; an admin who changes it gets it updated by setShareLinkBase().
// Empty means "the address this page is open on", as before.

let saved = null

// Surrounding spaces and a single trailing slash go, as on the server
const tidy = (value) => (typeof value === 'string' ? value.trim().replace(/\/$/, '') : '')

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

// Same rules as the server (App\Support\ShareLinks): empty, or http(s) with
// a host name and an optional port only (no path, ?query, #fragment or
// user:password@), at most 255 characters. Like the server, only plain ASCII
// host names (letters, digits, - and ., an IDN typed as xn--...) or a
// bracketed IPv6 address. No path, because Erugo serves its pages and API
// from the root of a domain.
const LABEL = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?'
const ADDRESS = new RegExp(`^https?://(?:${LABEL}(?:\\.${LABEL})*|\\[[0-9a-f:.]+\\])(?::\\d{1,5})?$`, 'i')

export const isValidShareLinkBase = (value) => {
  const tidied = tidy(value)
  if (tidied === '') return true
  if (tidied.length > 255) return false
  if (/[?#\s]/.test(tidied) || /[^\x21-\x7e]/.test(tidied)) return false
  if (!ADDRESS.test(tidied)) return false
  try {
    const url = new URL(tidied)
    return ['http:', 'https:'].includes(url.protocol) && url.hostname !== '' && url.pathname === '/'
  } catch {
    return false
  }
}
