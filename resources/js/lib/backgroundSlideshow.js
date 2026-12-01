// Helpers for the custom background slideshow (components/layout/background.vue).

// A random position in a list of `count` backgrounds. The first image used to
// be shown first on every page load, because the index started at 0 and only
// the first slideshow tick picked a random one (#185).
export const randomIndex = (count, random = Math.random) => {
  return count > 0 ? Math.floor(random() * count) : 0
}

// The slideshow interval in milliseconds, or null when the slideshow is off.
// The setting is in seconds and 0 means "off, show a random image on each page
// load", but it went straight into setInterval, so 0 swapped the image every
// few milliseconds and the fade never finished (#172).
export const slideshowDelayMs = (seconds) => {
  const value = Number(seconds)
  return Number.isFinite(value) && value > 0 ? value * 1000 : null
}
