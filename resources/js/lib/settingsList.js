// Settings store lists as a single comma-separated string. Accept pasted
// lines as well, without treating the punctuation inside IPv6 or CIDR as separators.
export const listItems = value => [...new Set(
  String(value ?? '').split(/[,\r\n]/).map(item => item.trim()).filter(Boolean)
)]

export function updateList(value, draft, original = null) {
  const items = listItems(value)
  const index = items.indexOf(original)
  const additions = listItems(draft)
  if (index === -1) items.push(...additions)
  else items.splice(index, 1, ...additions)
  return [...new Set(items)].join(',')
}
