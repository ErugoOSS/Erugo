// Turn a { key: value } map of settings into the [{ key, value }] list the
// settings API takes. Every value goes over as a string.
//
// null and undefined go over as an empty string. They used to fall into the
// object branch below (typeof null is 'object') and get saved as the text
// "null", which then turned up in places like the sender name on emails.
export const settingsToEntries = (settings) => {
  return Object.keys(settings).map((key) => {
    let value = settings[key]

    if (value === null || value === undefined) {
      value = ''
    } else if (typeof File !== 'undefined' && value instanceof File) {
      value = value.name
    } else if (Array.isArray(value)) {
      value = value.join(',')
    } else if (typeof value === 'object') {
      value = JSON.stringify(value)
    }

    return { key, value: value + '' }
  })
}
