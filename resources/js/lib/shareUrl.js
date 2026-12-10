// The public link to a share. It is built from the site root, like the rest of
// the app's links (see getApiUrl in utils.js). It used to be built from the
// current address minus its last path segment, which only worked on the home
// page: after a password reset the link became /reset-password/shares/<id>
// (#126), and from the settings panel /#settings/shares/<id> (#201).
export const buildShareUrl = (longId, origin = window.location.origin) => {
  return `${origin.replace(/\/+$/, '')}/shares/${longId}`
}
