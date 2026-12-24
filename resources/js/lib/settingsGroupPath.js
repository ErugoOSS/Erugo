// Path and query for reading a settings group, e.g. 'system.auth' or
// 'system.*' (the group and all its sub-groups).
//
// The "and sub-groups" part goes in the query string instead of as a `*` in
// the path: IIS/ASP.NET rejects any path containing `*` with 400 Bad Request
// by default, so the settings pages didn't load behind IIS (#286).
export const settingsGroupPath = (group) => {
  if (group.endsWith('.*')) {
    return `${encodeURIComponent(group.slice(0, -2))}?with_subgroups=1`
  }
  return encodeURIComponent(group)
}
