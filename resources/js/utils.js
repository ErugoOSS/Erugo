import { computed } from 'vue'
import { formatLocale } from './lib/languages.js'

const simpleUUID = () => {
  //this isn't cryptographically secure, but it's good enough for our purposes
  //our purposes being a simple unique string to track upload progress via SSE
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
      const r = Math.random() * 16 | 0;
      const v = c === 'x' ? r : (r & 0x3 | 0x8);
      return v.toString(16);
  });
}

// Turns seconds into "45s", "2m 05s" or "1h 05m". The second unit is padded to
// two digits so the text doesn't change width every tick. Pass { h, m, s } to
// use translated unit labels.
const niceTime = (seconds, units = {}) => {
  const { h = 'h', m = 'm', s = 's' } = units
  // Round once up front, otherwise 59.6s shows as "60s" and 119.6s as "1m 60s"
  const total = Number.isFinite(seconds) && seconds > 0 ? Math.round(seconds) : 0
  const pad = n => String(n).padStart(2, '0')
  if (total < 60) return `${total}${s}`
  if (total < 3600) return `${Math.floor(total / 60)}${m} ${pad(total % 60)}${s}`
  const minutes = Math.round(total / 60)
  return `${Math.floor(minutes / 60)}${h} ${pad(minutes % 60)}${m}`
}

// Look-alike characters (0/O, 1/l/I) are left out so the password can be read
// out or typed in by the person receiving the share.
const PASSWORD_CHARS = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'

const generatePassword = (length = 12) => {
  // Rejection sampling: drop bytes that would make some characters more
  // likely than others when wrapped with %.
  const limit = 256 - (256 % PASSWORD_CHARS.length)
  let password = ''
  while (password.length < length) {
    const bytes = window.crypto.getRandomValues(new Uint8Array(length * 2))
    for (const byte of bytes) {
      if (byte >= limit) continue
      password += PASSWORD_CHARS[byte % PASSWORD_CHARS.length]
      if (password.length === length) break
    }
  }
  return password
}

const sizeFormats = computed(() =>
  ['byte', 'kilobyte', 'megabyte', 'gigabyte'].map((unit, index) =>
    new Intl.NumberFormat(formatLocale.value, {
      style: 'unit',
      unit,
      unitDisplay: index ? 'short' : 'long',
      minimumFractionDigits: index ? 2 : 0,
      maximumFractionDigits: index ? 2 : 0
    })
  )
)

const niceFileSize = size => {
  let value = Number(size) || 0
  let index = 0
  while (value >= 1024 && index < sizeFormats.value.length - 1) {
    value /= 1024
    index++
  }
  return sizeFormats.value[index].format(value)
}

const niceFileType = type => {
  if (!type) return 'Unknown'
  if(type == 'unknown') return 'Unknown'
  let mimeType = type?.split('/')[1].split('+')[0]
  mimeType = mimeType.charAt(0).toUpperCase() + mimeType.slice(1)
  //split . and take the last part
  mimeType = mimeType.split('.').pop()
  return mimeType.toLowerCase()
}

const niceExpirationDate = date => {
  //take date and return human readable
  return new Date(date).toLocaleDateString(formatLocale.value)
}

const timeUntilExpiration = date => {
  //take date and return time until expiration in human readable format
  const now = new Date()
  const expiration = new Date(date)
  const diffTime = expiration.getTime() - now.getTime()
  const diffDays = Math.floor(diffTime / (1000 * 60 * 60 * 24))
  const diffHours = Math.floor((diffTime % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60))
  const diffMinutes = Math.floor((diffTime % (1000 * 60 * 60)) / (1000 * 60))
  return {
    days: diffDays,
    hours: diffHours,
    minutes: diffMinutes
  }
}

const getApiUrl = () => {
  return window.location.origin 
}

const getTusdUrl = () => {
  // tusd is proxied through Caddy at /files/ in both dev and prod
  // Build URL explicitly from protocol and host to ensure HTTPS is respected
  const protocol = window.location.protocol
  const host = window.location.host
  const url = `${protocol}//${host}/files/`
  return url
}

const niceFileName = name => {
  const nameWithoutExt = name.split('.').slice(0, -1).join('.')
  const ext = name.split('.').pop()
  return nameWithoutExt.length > 10 ? nameWithoutExt.slice(0, 15) + '...' + ext : name
}

const niceString = str => {
  return str.length > 20 ? str.slice(0, 20) + '...' : str
}

const niceDate = date => {
  return new Date(date).toLocaleDateString(formatLocale.value)
}

const niceNumber = number => {
  if (number < 1000) return number
  if (number < 1000000) return `${(number / 1000).toFixed(1)}k`
  if (number < 1000000000) return `${(number / 1000000).toFixed(1)}m`
  return `${(number / 1000000000).toFixed(1)}b`
}

const mapSettings = (settingsGroup) => {
  const settings = []
  const keys = Object.keys(settingsGroup)
  for (const key of keys) {
    let setting = settingsGroup[key]
    settings[setting.key] = convertToRealType(setting.value)
  }
  return settings
}

const convertToRealType = value => {
  //boolean true
  if (value === 'true') return true
  //boolean false
  if (value === 'false') return false
  //null
  if (value === 'null') return null
  //real null
  if (value === null) return null
  //empty string - return as-is (don't convert to number)
  if (value === '') return value
  //number (check for non-empty string that is numeric)
  if (!isNaN(value) && value.trim() !== '') return parseFloat(value)
  //array
  if (value.startsWith('[') && value.endsWith(']') && value.includes(',')) return JSON.parse(value)
  //object
  if (value.startsWith('{') && value.endsWith('}') && value.includes(':')) return JSON.parse(value)

  return value
}

export { generatePassword, niceTime, niceFileSize, niceFileType, niceExpirationDate, timeUntilExpiration, getApiUrl, getTusdUrl, simpleUUID, niceFileName, niceDate, niceString, niceNumber, mapSettings }
