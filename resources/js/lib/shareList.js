export const shareTitle = (share) => {
  const file = share.files.length === 1 ? share.files[0] : null
  return share.name || file?.original_name || file?.name || share.long_id
}

// In All Shares, two people can have identically named shares. Include the
// owner when identifying the target of an edit or a destructive action.
export const shareLabel = (share) => {
  const owner = share.user_email || share.user_name
  return owner ? `${shareTitle(share)} · ${owner}` : shareTitle(share)
}

export const shareStatus = (share) => {
  if (share.deleted) return 'deleted'
  if (share.expired) return 'expired'
  if (share.download_limit != null && Number(share.download_count) >= Number(share.download_limit)) return 'limit_reached'
  return 'active'
}

// Show the first matching filename or link if the collapsed row would
// otherwise give no indication of why it appeared in the search results.
export function matchingShareRows(shares, search, includeOwner = false) {
  const query = search.trim().toLowerCase()
  const matches = (text) => text?.toLowerCase().includes(query)
  const rows = []
  for (const share of shares) {
    let match = ''
    const ownerMatches = includeOwner && (matches(share.user_name) || matches(share.user_email))
    if (query && !ownerMatches && !matches(shareTitle(share))) {
      if (matches(share.long_id)) {
        match = share.long_id
      } else {
        const file = share.files.find((file) => matches(file.original_name) || matches(file.name))
        if (!file) continue
        match = matches(file.original_name) ? file.original_name : file.name
      }
    }
    const size = Number(share.size) || share.files.reduce((total, file) => total + (Number(file.size) || 0), 0)
    rows.push({ share, match, status: shareStatus(share), size })
  }
  return rows
}
