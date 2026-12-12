// The users endpoint can return account flags as booleans or database bits.
export const normalizeUser = (user) => ({
  ...user,
  admin: Number(user.admin) === 1,
  active: Number(user.active) === 1,
  is_guest: Number(user.is_guest) === 1,
  is_restricted: Number(user.is_restricted) === 1,
  must_change_password: Number(user.must_change_password) === 1,
  api_tokens_count: Number(user.api_tokens_count) || 0
})

export const userRole = (user) => {
  if (user.admin) return 'admin'
  if (user.is_guest) return 'guest'
  if (user.is_restricted) return 'restricted'
  return 'user'
}

// The status counts reflect the role and search, before a status is selected.
export const matchingUsers = (users, role, search) => {
  const query = search.trim().toLowerCase()
  return users.filter((user) => {
    if (role !== 'all' && role !== userRole(user)) return false
    if (!query) return true
    if (/^#\d+$/.test(query)) return query === `#${user.id}`
    return `${user.name || ''} ${user.email || ''}`.toLowerCase().includes(query)
  })
}

// The list remains unchanged until the server accepts the edit. Only fields
// the admin can edit here go back to the server.
export const userDraft = (user) => ({
  id: user?.id,
  name: user?.name || '',
  email: user?.email || '',
  admin: user?.admin ?? false
})
