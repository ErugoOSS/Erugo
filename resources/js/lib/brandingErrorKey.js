// Translation key for a failed save on the branding page. Logo and favicon
// uploads share error codes but not limits, so the logo has its own messages.
export const brandingErrorKey = (error) => {
  if (!error.code) return 'settings.branding.failed_to_save_settings'
  const upload = error.upload === 'logo' ? 'logo.' : ''
  return `settings.branding.errors.${upload}${error.code}`
}
