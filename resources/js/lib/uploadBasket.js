// Standalone files have no fullPath. Keep each original file in the tree
// so removing one row only removes that particular file.
export const withoutFile = (files, file) => files.filter(item => item !== file)

export function filesByDirectory(files) {
  const directory = () => ({ files: [], directories: Object.create(null) })
  const root = directory()
  for (const file of files) {
    let current = root
    for (const name of (file.path || '').split('/')) {
      if (!name) continue
      current.directories[name] ??= directory()
      current = current.directories[name]
    }
    current.files.push(file)
  }
  return root
}
