// Split a file name for display so that its end (where the number and the
// extension usually are) always stays visible, and only the start is cut with
// an ellipsis when the row is too narrow: "Concert - Magagnoli Bro…Number 5.mp4".
// Works on code points, so an emoji or other character outside the BMP is
// never split in half.
export const fileNameParts = (name, tailLength = 12) => {
  const chars = Array.from(name ?? '')
  if (chars.length <= tailLength * 2) {
    return { head: chars.join(''), tail: '' }
  }
  return { head: chars.slice(0, -tailLength).join(''), tail: chars.slice(-tailLength).join('') }
}
