// Split a file name for display so that its end (where the number and the
// extension usually are) always stays visible, and only the start is cut with
// an ellipsis when the row is too narrow: "Concert - Magagnoli Bro… Number 5.mp4".
// The two parts are laid out as separate boxes, so:
// - The split works on user-perceived characters (grapheme clusters), so an
//   emoji sequence or a letter with a combining accent (macOS file names are
//   often decomposed, "u" + U+0308) is never cut apart.
// - Names with right-to-left characters (Hebrew, Arabic, ...) aren't split:
//   the two boxes would put the halves in the wrong visual order and break
//   Arabic letter joining. They are cut at the end like any other text.
// - A space at the cut would be dropped at the end or start of a box, gluing
//   two words together, so it becomes a no-break space at the start of the tail.
const segmenter = typeof Intl !== 'undefined' && Intl.Segmenter
  ? new Intl.Segmenter(undefined, { granularity: 'grapheme' })
  : null
const RTL = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC\u{10800}-\u{10FFF}\u{1E800}-\u{1EFFF}]/u

// The upload list re-renders on every progress update, and segmenting is far
// slower than Array.from, so results are cached and plain ASCII names (where
// every character is one code point) skip the segmenter.
const cache = new Map()

export const fileNameParts = (name, tailLength = 12) => {
  name = name ?? ''
  const key = tailLength + ':' + name
  let parts = cache.get(key)
  if (!parts) {
    if (cache.size >= 20000) cache.clear()
    parts = split(name, tailLength)
    cache.set(key, parts)
  }
  return parts
}

const split = (name, tailLength) => {
  const chars = segmenter && /[^\x00-\x7F]/.test(name)
    ? Array.from(segmenter.segment(name), (s) => s.segment)
    : Array.from(name)
  if (chars.length <= tailLength * 2 || RTL.test(name)) {
    return { head: name, tail: '' }
  }
  let head = chars.slice(0, -tailLength).join('')
  let tail = chars.slice(-tailLength).join('')
  if (/[ \t\n\r\f]$/.test(head) || /^[ \t\n\r\f]/.test(tail)) {
    head = head.replace(/[ \t\n\r\f]+$/, '')
    tail = '\u00A0' + tail.replace(/^[ \t\n\r\f]+/, '')
  }
  return { head, tail }
}
