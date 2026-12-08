import { getApiUrl, getTusdUrl } from './utils'
import { store, uploadController } from './store'
import { jwtDecode } from 'jwt-decode'
import { useToast } from 'vue-toastification'
import debounce from './debounce'
import * as tus from 'tus-js-client'
import { watch } from 'vue'
import JSZip from 'jszip'
import { settingsToEntries } from './lib/settingsPayload'
import { createSessionRefresher, createTusSessionGuard } from './lib/sessionRefresh'

// Bundling configuration for small files
const BUNDLE_CONFIG = {
  minFileCount: 50, // Minimum number of files to trigger bundling
  maxFileSizeBytes: 102400, // Files under 100KB are considered "small"
  minSmallFileRatio: 0.7 // At least 70% of files must be small to trigger bundling
}

/**
 * Check if the files should be bundled based on count and size distribution
 */
const shouldBundleFiles = (files) => {
  if (files.length < BUNDLE_CONFIG.minFileCount) {
    return false
  }

  const smallFileCount = files.filter((f) => f.size <= BUNDLE_CONFIG.maxFileSizeBytes).length
  const smallFileRatio = smallFileCount / files.length

  const shouldBundle = smallFileRatio >= BUNDLE_CONFIG.minSmallFileRatio

  console.log('[shouldBundleFiles]', {
    totalFiles: files.length,
    smallFileCount,
    smallFileRatio: (smallFileRatio * 100).toFixed(1) + '%',
    threshold: BUNDLE_CONFIG.minSmallFileRatio * 100 + '%',
    willBundle: shouldBundle
  })

  return shouldBundle
}

/**
 * Bundle multiple files into a single zip file
 * Preserves file paths in the zip structure
 * @returns {Promise<{blob: Blob, manifest: Object}>} The zip blob and manifest of files
 */
const bundleFilesIntoZip = async (files, onProgress) => {
  const zip = new JSZip()
  const manifest = {
    version: 1,
    files: []
  }

  console.log('[bundleFilesIntoZip] Starting to bundle', files.length, 'files')

  for (let i = 0; i < files.length; i++) {
    const file = files[i]
    // Use fullPath if available (for folder uploads), otherwise just the name
    const filePath = file.fullPath || file.name

    // Add to zip - JSZip handles the folder structure automatically from the path
    zip.file(filePath, file)

    // Track in manifest
    manifest.files.push({
      path: filePath,
      originalName: file.name,
      size: file.size,
      type: file.type || 'application/octet-stream'
    })

    if (onProgress) {
      onProgress({
        phase: 'bundling',
        current: i + 1,
        total: files.length,
        percentage: Math.round(((i + 1) / files.length) * 100)
      })
    }
  }

  // Add manifest to the zip
  zip.file('__erugo_manifest__.json', JSON.stringify(manifest, null, 2))

  console.log('[bundleFilesIntoZip] Generating zip...')

  // Generate the zip blob
  const blob = await zip.generateAsync(
    { type: 'blob', compression: 'DEFLATE', compressionOptions: { level: 6 } },
    (metadata) => {
      if (onProgress) {
        onProgress({
          phase: 'compressing',
          percentage: Math.round(metadata.percent)
        })
      }
    }
  )

  console.log('[bundleFilesIntoZip] Bundle complete', {
    originalFileCount: files.length,
    bundleSize: blob.size,
    originalTotalSize: files.reduce((sum, f) => sum + f.size, 0)
  })

  return { blob, manifest }
}

/**
 * Upload files as a bundle (zipped together)
 * Used when there are many small files to avoid tusd hook overload
 */
const uploadBundledFiles = async (
  files,
  uploadId,
  shareName,
  shareDescription,
  recipients,
  expiryDate,
  password,
  passwordConfirm,
  onProgress,
  onComplete,
  onError,
  limits = {}
) => {
  try {
    // Phase 1: Bundle the files
    onProgress({
      phase: 'bundling',
      percentage: 0,
      message: 'Preparing files...'
    })

    const { blob, manifest } = await bundleFilesIntoZip(files, (bundleProgress) => {
      onProgress({
        phase: bundleProgress.phase,
        percentage: bundleProgress.percentage,
        message:
          bundleProgress.phase === 'bundling'
            ? `Preparing files (${bundleProgress.current}/${bundleProgress.total})...`
            : `Compressing (${bundleProgress.percentage}%)...`
      })
    })

    // Create a File object from the blob for tus upload
    const bundleFile = new File([blob], '__erugo_bundle__.zip', {
      type: 'application/zip'
    })

    console.log('[uploadBundledFiles] Bundle created', {
      originalFiles: files.length,
      bundleSize: bundleFile.size
    })

    // Phase 2: Upload the bundle
    onProgress({
      phase: 'uploading',
      percentage: 0,
      uploadedBytes: 0,
      totalBytes: bundleFile.size,
      currentFile: 1,
      totalFiles: 1,
      currentFileName: `Bundle (${files.length} files)`
    })

    const uploadResult = await new Promise((resolve, reject) => {
      const upload = uploadFileWithTus(
        bundleFile,
        (progress) => {
          onProgress({
            phase: 'uploading',
            percentage: progress.percentage,
            uploadedBytes: progress.uploadedBytes,
            totalBytes: progress.totalBytes,
            currentFile: 1,
            totalFiles: 1,
            currentFileName: `Bundle (${files.length} files)`
          })
        },
        (result) => {
          resolve(result)
        },
        (error) => {
          reject(error)
        },
        // Pass bundle metadata to tus
        {
          isBundle: 'true',
          bundleFileCount: String(files.length)
        },
        { uploadSpeedLimitKbps: limits.uploadSpeedLimitKbps }
      )
    })

    console.log('[uploadBundledFiles] Bundle uploaded', uploadResult)

    // Phase 3: Create the share
    onProgress({
      phase: 'creating',
      percentage: 100,
      message: 'Creating share...'
    })

    const apiUrl = getApiUrl()
    const response = await fetchShareFinalization(`${apiUrl}/api/uploads/create-share-from-uploads`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        Authorization: `Bearer ${store.jwt}`
      },
      body: JSON.stringify({
        upload_id: uploadId,
        name: shareName,
        description: shareDescription,
        recipients: recipients,
        uploadIds: [uploadResult.uploadId],
        filePaths: {}, // Not needed for bundles, paths are in the manifest
        expiry_date: expiryDate,
        password: password,
        password_confirm: passwordConfirm,
        download_speed_limit_kbps: limits.downloadSpeedLimitKbps || 0,
        reverse_share_invite_id: limits.reverseShareInviteId || null,
        isBundle: true
      })
    }, onComplete)

    if (!response.ok) {
      const data = await response.json()
      throw new Error(data.message || 'Failed to create share from bundle')
    }

    const data = await response.json()
    console.log('[uploadBundledFiles] Share created successfully')
    onComplete(data)
  } catch (error) {
    console.error('[uploadBundledFiles] Error:', error)
    onError(error)
  }
}

// Keep only an in-memory retry callback bound to the original account.
// A pending/busy response guarantees the share was not published.
const fetchShareFinalization = async (url, options, onComplete, owner = store.userId) => {
  if (!store.isLoggedIn() || store.userId !== owner) throw new Error('Session changed. Please sign in again.')
  const response = await fetchWithAuth(url, { ...options, headers: { ...options.headers, Authorization: `Bearer ${store.jwt}` } })
  if ([409, 503].includes(response.status)) {
    const body = await response.clone().json().catch(() => ({}))
    if (['ANTIVIRUS_PENDING', 'UPLOAD_FINALIZATION_BUSY'].includes(body.code)) {
      const error = new Error(body.message || 'Upload retained. Retry finalization.')
      error.retryFinalization = async () => {
        const result = await fetchShareFinalization(url, options, onComplete, owner)
        if (!result.ok) throw new Error((await result.json()).message || 'Share finalization failed')
        onComplete(await result.json())
      }
      throw error
    }
  }
  return response
}

const apiUrl = getApiUrl()
const toast = useToast()
const addAuthHeader = () => ({
  Authorization: `Bearer ${store.jwt}`
})

const addJsonHeader = () => ({
  'Content-Type': 'application/json',
  Accept: 'application/json'
})

// Single-flight refresh for authenticated calls; the guest/normal sign-in
// bootstrap still uses the raw refresh() function.
const refreshSession = createSessionRefresher(store, () => refresh())

// Wrapper for fetch that handles auth refresh
const fetchWithAuth = async (url, options = {}) => {
  const originalUserId = store.userId
  const originalJwt = store.jwt
  // Add auth header if not present
  if (!options.headers?.Authorization) {
    options.headers = {
      ...options.headers,
      ...addAuthHeader()
    }
  }

  try {
    let response = await fetch(url, options)
    const deadline = Date.now() + 10 * 60 * 1000
    while ((response.status === 503 || response.status === 409) && Date.now() < deadline) {
      let body
      try { body = await response.clone().json() } catch { break }
      if (!['ANTIVIRUS_PENDING', 'UPLOAD_FINALIZATION_BUSY'].includes(body.code)) break
      if (store.userId !== originalUserId || !store.isLoggedIn()) throw new Error('Session changed. Please sign in again.')
      await new Promise(resolve => setTimeout(resolve, 3000))
      options.headers = { ...options.headers, Authorization: `Bearer ${store.jwt}` }
      response = await fetch(url, options)
    }

    // If response is OK, return as-is
    if (response.ok) {
      return response
    }

    // Handle 401 or 403
    if (response.status === 401 || response.status === 403) {
      // Clone the response so we can read the body
      const clonedResponse = response.clone()
      const responseData = await clonedResponse.json()

      // Check for password change required in response body
      if (responseData?.message === 'Password change required') {
        store.setSettingsOpen(false)
        debouncedPasswordChangeRequired()
        throw new Error('PASSWORD_CHANGE_REQUIRED')
      }

      // For 401, try to refresh token
      if (response.status === 401) {
        try {
          const jwt = await refreshSession(originalUserId, originalJwt)

          // The replacement JWT is also stored for subsequent calls and tus.
          options.headers = {
            ...options.headers,
            Authorization: `Bearer ${jwt}`
          }

          // Retry original request with new token
          return await fetch(url, options)
        } catch (refreshError) {
          // If refresh fails, proceed to logout
        }
      }

      // If we reach here, either:
      // 1. It was a 403 without password change required
      // 2. It was a 401 and token refresh failed
      // In both cases, we log the user out
      // Do not clear a newer login that completed while this request waited.
      if (store.userId === originalUserId && store.jwt === originalJwt) {
        store.setMultiple({
          admin: false,
          loggedIn: false,
          jwt: '',
          jwtExpires: null
        })
      }
      throw new Error('Session expired. Please login again.')
    }

    // Handle other error status codes
    return response
  } catch (error) {
    // Rethrow password change required error
    if (error.message === 'PASSWORD_CHANGE_REQUIRED') {
      throw error
    }
    // Handle other errors
    throw error
  }
}

// Auth Methods (these don't use fetchWithAuth since they handle auth directly)

export const resetPassword = async (token, email, password, password_confirmation) => {
  const response = await fetch(`${apiUrl}/api/auth/reset-password`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      token,
      email,
      password,
      password_confirmation
    })
  })
  const data = await response.json()
  if (!response.ok) {
    // TWO_FACTOR_REQUIRED: the password was changed, but signing in still
    // needs the second factor. error.data has the challenge.
    const error = new Error(data.message)
    error.code = data.code
    error.data = data.data
    throw error
  }
  return data
}

export const forgotPassword = async (email) => {
  const response = await fetch(`${apiUrl}/api/auth/forgot-password`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      email
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

// Self-registration methods
export const getRegistrationSettings = async () => {
  const response = await fetch(`${apiUrl}/api/auth/registration-settings`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const registerUser = async (name, email, password, password_confirmation) => {
  const response = await fetch(`${apiUrl}/api/auth/register`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      name,
      email,
      password,
      password_confirmation
    })
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.errors = data.data?.errors
    throw error
  }
  return data
}

export const verifyEmail = async (email, code) => {
  const response = await fetch(`${apiUrl}/api/auth/verify-email`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      email,
      code
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const resendVerificationCode = async (email) => {
  const response = await fetch(`${apiUrl}/api/auth/resend-verification`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      email
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const login = async (email, password) => {
  const response = await fetch(`${apiUrl}/api/auth/login`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      email,
      password
    })
  })
  const data = await response.json()
  if (!response.ok) {
    // TWO_FACTOR_REQUIRED carries the challenge in error.data.
    const error = new Error(data.message)
    error.code = data.code
    error.data = data.data
    throw error
  }
  return buildAuthSuccessData(data)
}

// ----- two-factor authentication -----

const jsonOrThrow = async (response) => {
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.code = data.code
    error.data = data.data
    throw error
  }
  return data
}

// Second step of sign-in. method is 'totp' or 'recovery'.
export const twoFactorLogin = async (twoFactorToken, method, code) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor`, {
    method: 'POST',
    credentials: 'include',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ two_factor_token: twoFactorToken, method, code })
  })
  return buildAuthSuccessData(await jsonOrThrow(response))
}

export const twoFactorPasskeyOptions = async (twoFactorToken) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor/passkey/options`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ two_factor_token: twoFactorToken })
  })
  return (await jsonOrThrow(response)).data.options
}

export const twoFactorPasskeyLogin = async (twoFactorToken, credential) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor/passkey`, {
    method: 'POST',
    credentials: 'include',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ two_factor_token: twoFactorToken, credential })
  })
  return buildAuthSuccessData(await jsonOrThrow(response))
}

// The mobile app's passkey page (/auth/app-passkey). `state` comes from the
// page's address and stands in for the app's sign-in challenge.
export const appPasskeyOptions = async (state) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor/app-passkey/options`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ state })
  })
  return (await jsonOrThrow(response)).data.options
}

// Returns the link that takes the browser back to the app.
export const appPasskeyAnswer = async (state, credential) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor/app-passkey`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ state, credential })
  })
  return (await jsonOrThrow(response)).data.redirect_url
}

// Signing in with just a passkey, when an admin has turned it on. The options
// come with a token that ties them to the sign-in that follows.
export const passkeyLoginOptions = async () => {
  const response = await fetch(`${apiUrl}/api/auth/passkey/options`, {
    method: 'POST',
    headers: { ...addJsonHeader() }
  })
  return (await jsonOrThrow(response)).data
}

export const passkeyLogin = async (token, credential) => {
  const response = await fetch(`${apiUrl}/api/auth/passkey/login`, {
    method: 'POST',
    credentials: 'include',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ token, credential })
  })
  return buildAuthSuccessData(await jsonOrThrow(response))
}

// First-time setup after the password, for someone the admin requires to use
// two-factor. Only the setup token from the sign-in response works here, and
// adding the first method finishes the sign-in.
const twoFactorSetupRequest = async (path, body) => {
  const response = await fetch(`${apiUrl}/api/auth/two-factor/setup${path}`, {
    method: 'POST',
    credentials: 'include',
    headers: { ...addJsonHeader() },
    body: JSON.stringify(body)
  })
  return jsonOrThrow(response)
}

// The session to sign in with, and the recovery codes to show once first.
const setupFinished = (data) => ({
  session: buildAuthSuccessData(data),
  recoveryCodes: data.data.recovery_codes || []
})

export const setupStartTotp = async (setupToken) =>
  (await twoFactorSetupRequest('/totp', { setup_token: setupToken })).data
export const setupConfirmTotp = async (setupToken, code) =>
  setupFinished(await twoFactorSetupRequest('/totp/confirm', { setup_token: setupToken, code }))
export const setupPasskeyOptions = async (setupToken) =>
  (await twoFactorSetupRequest('/passkey/options', { setup_token: setupToken })).data.options
export const setupAddPasskey = async (setupToken, name, credential) =>
  setupFinished(await twoFactorSetupRequest('/passkey', { setup_token: setupToken, name, credential }))

// Managing your own second factors. Every change needs the current password.
const twoFactorRequest = async (path, method = 'GET', body = null) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/me/two-factor${path}`, {
    method,
    headers: { ...addJsonHeader() },
    ...(body ? { body: JSON.stringify(body) } : {})
  })
  return (await jsonOrThrow(response)).data
}

export const getTwoFactorStatus = () => twoFactorRequest('')
export const startTotpSetup = (password) => twoFactorRequest('/totp/setup', 'POST', { password })
export const confirmTotpSetup = (code) => twoFactorRequest('/totp/confirm', 'POST', { code })
export const disableTotp = (password) => twoFactorRequest('/totp', 'DELETE', { password })
export const regenerateRecoveryCodes = (password) => twoFactorRequest('/recovery-codes', 'POST', { password })
export const getPasskeyRegistrationOptions = async (password) =>
  (await twoFactorRequest('/passkeys/options', 'POST', { password })).options
export const registerPasskey = (name, credential) => twoFactorRequest('/passkeys', 'POST', { name, credential })
export const deletePasskey = (id, password) => twoFactorRequest(`/passkeys/${id}`, 'DELETE', { password })

export const resetUserTwoFactor = async (userId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${userId}/two-factor`, {
    method: 'DELETE',
    headers: { ...addJsonHeader() }
  })
  return jsonOrThrow(response)
}

export const sendReverseShareInvite = async (email, name, message, uploadSpeedLimitKbps = 0) => {
  const response = await fetchWithAuth(`${apiUrl}/api/reverse-shares/invite`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      recipient_name: name,
      recipient_email: email,
      message: message,
      upload_speed_limit_kbps: uploadSpeedLimitKbps
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const getActiveReverseShareUploadSettings = async (inviteId = null) => {
  const query = inviteId ? `?invite_id=${encodeURIComponent(inviteId)}` : ''
  const response = await fetchWithAuth(`${getApiUrl()}/api/reverse-shares/active-upload-settings${query}`, {
    method: 'GET', headers: { Accept: 'application/json' }
  })
  const data = await response.json()
  if (!response.ok) throw new Error(data.message)
  return data.data
}

export const acceptReverseShareInvite = async (token) => {
  const response = await fetch(`${apiUrl}/api/reverse-shares/accept`, {
    method: 'POST',
    credentials: 'include',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return buildAuthSuccessData(data)
}

export const acceptReverseShareInviteById = async (inviteId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/reverse-shares/accept-by-id`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      invite_id: inviteId
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const refresh = async () => {
  const response = await fetch(`${apiUrl}/api/auth/refresh`, {
    method: 'POST',
    credentials: 'include'
  })
  const data = await response.json()
  if (!response.ok) {
    // TWO_FACTOR_SETUP_REQUIRED: the admin now requires two-factor and this
    // session started without it, so the sign-in page says why.
    const error = new Error(data.message)
    error.code = data.code
    throw error
  }
  return buildAuthSuccessData(data)
}

export const logout = async () => {
  try {
    await fetch(`${apiUrl}/api/auth/logout`, {
      method: 'POST',
      credentials: 'include'
    })
  } catch (error) {
    // ignore
  }

  store.setMultiple({
    admin: false,
    loggedIn: false,
    jwt: '',
    jwtExpires: null
  })

  return true
}

// User Methods
export const getUsers = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/users`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const createUser = async (user) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(user)
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data
}

export const updateUser = async (user) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${user.id}`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(user)
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data
}

export const updateMyProfile = async (user) => {
  //unset empty fields
  Object.keys(user).forEach((key) => {
    if (user[key] === '' || user[key] === null) {
      delete user[key]
    }
  })

  const response = await fetchWithAuth(`${apiUrl}/api/users/me`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(user)
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data.user
}

export const deleteUser = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${id}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data
}

export const activateUser = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${id}/activate`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data.user
}

export const resendActivation = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${id}/resend-activation`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data
}

export const forceResetPassword = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/${id}/force-reset-password`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data
}

// Settings Methods
export const getSettingsByGroup = async (group) => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/group/${group}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.settings
}

export const getSettingById = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/${id}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.setting
}

// extraEntries are sent as-is, for secret settings that need { key, value, clear }.
export const saveSettingsById = async (settings, extraEntries = []) => {
  const settingsArray = settingsToEntries(settings)

  const response = await fetchWithAuth(`${apiUrl}/api/settings`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ settings: [...settingsArray, ...extraEntries] })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const saveLogo = async (logoFile) => {
  const formData = new FormData()
  formData.append('logo', logoFile)

  const response = await fetchWithAuth(`${apiUrl}/api/settings/logo`, {
    method: 'POST',
    body: formData
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.code = data.error_code || 'unknown_error'
    throw error
  }
  return data.data
}

export const resetLogo = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/logo`, {
    method: 'DELETE'
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

// Save settings during first-run setup (after authentication)
export const saveFirstRunSettings = async (settings) => {
  // Save text-based settings first
  const settingsToSave = []

  if (settings.application_name) {
    settingsToSave.push({ key: 'application_name', value: settings.application_name })
  }
  if (settings.application_url) {
    settingsToSave.push({ key: 'application_url', value: settings.application_url })
  }

  // Save text settings if any
  if (settingsToSave.length > 0) {
    await saveSettingsById(Object.fromEntries(settingsToSave.map((s) => [s.key, s.value])))
  }

  // Upload logo if provided
  if (settings.logo instanceof File) {
    await saveLogo(settings.logo)
  }

  return true
}

export const saveFavicon = async (faviconFile) => {
  const formData = new FormData()
  formData.append('favicon', faviconFile)

  const response = await fetchWithAuth(`${apiUrl}/api/settings/favicon`, {
    method: 'POST',
    body: formData
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.code = data.error_code || 'unknown_error'
    throw error
  }
  return data.data
}

export const deleteFavicon = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/favicon`, {
    method: 'DELETE'
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const resetFavicon = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/favicon`, {
    method: 'DELETE'
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const getFaviconStatus = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/favicon/status`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getProxyStatus = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/proxy-status`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getLicenceStatus = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/licence-status`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

// Asks the server to fetch the licence from erugo.app again now.
export const refreshLicence = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/licence-refresh`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const installCustomTheme = async (name, file) => {
  const formData = new FormData()
  formData.append('name', name)
  formData.append('file', file)

  const response = await fetchWithAuth(`${apiUrl}/api/themes/install`, {
    method: 'POST',
    body: formData
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.theme
}

export const getBackgroundImages = async () => {
  const response = await fetch(`${apiUrl}/api/backgrounds`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getSystemInfo = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/stats/system-info`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

// Makes a diagnostics bundle and saves it in the browser. Returns the zip's
// password, which the server doesn't keep.
export const downloadDiagnosticsBundle = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/stats/diagnostics`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json().catch(() => ({}))
  if (!response.ok) {
    const error = new Error(data.message || 'Failed to create the diagnostics bundle')
    error.status = response.status
    throw error
  }

  const { filename, key, zip } = data.data
  const bytes = Uint8Array.from(atob(zip), (c) => c.charCodeAt(0))
  const url = URL.createObjectURL(new Blob([bytes], { type: 'application/zip' }))
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  // Some browsers cancel the download if the link goes away straight after the click
  setTimeout(() => URL.revokeObjectURL(url), 1000)

  return { filename, key }
}

export const saveBackgroundImage = async (backgroundImage) => {
  const formData = new FormData()
  formData.append('background_image', backgroundImage)

  const response = await fetchWithAuth(`${apiUrl}/api/settings/backgrounds`, {
    method: 'POST',
    body: formData
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const deleteBackgroundImage = async (file) => {
  const response = await fetchWithAuth(`${apiUrl}/api/settings/backgrounds/${file}`, {
    method: 'DELETE'
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

// Share Methods
export const getMyShares = async (showDeletedShares = false) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares?show_deleted=${showDeletedShares}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.shares
}

export const getAllShares = async (showDeletedShares = false, userId = null) => {
  let url = `${apiUrl}/api/shares/all?show_deleted=${showDeletedShares}`
  if (userId) {
    url += `&user_id=${userId}`
  }
  const response = await fetchWithAuth(url, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.shares
}

export const expireShare = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/expire`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const extendShare = async (id, payload = {}) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/extend`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(payload)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const addFilesToShare = async (shareId, uploadIds, filePaths) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${shareId}/add-files`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify({ uploadIds, filePaths })
  })
  const data = await response.json()
  if (!response.ok) throw new Error(data.message)
  return data.data.share
}

export const replaceShareFile = async (shareId, uploadId, filePath, name = null) => {
  const payload = { uploadIds: [uploadId], filePaths: { [uploadId]: filePath } }
  if (name) payload.name = name
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${shareId}/replace-file`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify(payload)
  })
  const data = await response.json()
  if (!response.ok) throw new Error(data.message)
  return data.data.share
}

export const setDownloadLimit = async (id, amount) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/set-download-limit`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      amount
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const pruneExpiredShares = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/prune-expired`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.shares
}

export const requestShareDeletion = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/request-deletion`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const deleteShareImmediately = async (id, confirmation) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/delete-immediately`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ confirmation })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const undoShareDeletion = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}/undo-deletion`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

export const purgeShare = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${id}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const cloneShare = async (shareId, name = null) => {
  const body = {}
  if (name) body.name = name
  const response = await fetchWithAuth(`${apiUrl}/api/shares/${shareId}/clone`, {
    method: 'POST',
    headers: { ...addJsonHeader() },
    body: JSON.stringify(body)
  })
  const data = await response.json()
  if (!response.ok) throw new Error(data.message)
  return data.data.share
}

// Plain fetch rather than fetchWithAuth: a wrong share password comes back
// as 401, and fetchWithAuth would treat that as an expired login. The share
// page uses the HttpOnly refresh cookie, including when opened in a new tab.
export const getShare = async (id, password = null) => {
  const headers = { ...addJsonHeader() }
  if (password) {
    headers['X-Share-Password'] = password
  }
  const response = await fetch(`${apiUrl}/api/shares/${id}`, {
    method: 'GET',
    credentials: 'same-origin',
    cache: 'no-store',
    headers
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.share
}

// Theme Methods
export const getThemes = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/themes`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.themes
}

export const saveTheme = async (theme) => {
  const response = await fetchWithAuth(`${apiUrl}/api/themes`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(theme)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.theme
}

export const deleteTheme = async (name) => {
  const response = await fetchWithAuth(`${apiUrl}/api/themes/`, {
    method: 'DELETE',
    body: JSON.stringify({
      name
    }),
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const setActiveTheme = async (name) => {
  const response = await fetchWithAuth(`${apiUrl}/api/themes/set-active`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      name
    })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return true
}

export const getActiveTheme = async () => {
  const response = await fetch(`${apiUrl}/api/themes/active`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.theme
}

//public auth provider methods
export const getAvailableAuthProviders = async () => {
  const response = await fetch(`${apiUrl}/api/available-auth-providers`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.authProviders
}

//private auth provider methods
export const getAuthProviders = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/auth-providers`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.authProviders
}

export const getCallbackUrl = async (uuid) => {
  const response = await fetchWithAuth(`${apiUrl}/api/auth-providers/${uuid}/callback-url`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.callbackUrl
}

export const bulkUpdateAuthProviders = async (providers) => {
  const payload = {
    providers: providers.map((provider) => ({
      id: provider.id,
      name: provider.name,
      provider_config: provider.provider_config,
      class: provider.class,
      enabled: provider.enabled,
      allow_registration: provider.allow_registration,
      uuid: provider.uuid
    }))
  }
  const response = await fetchWithAuth(`${apiUrl}/api/auth-providers/bulk-update`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(payload)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const deleteAuthProvider = async (id) => {
  const response = await fetchWithAuth(`${apiUrl}/api/auth-providers/${id}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getAvailableProviderTypes = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/auth-providers/available-types`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.providers
}

export const unlinkProvider = async (providerId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/me/providers/${providerId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.code = data.code
    throw error
  }
  return data.data
}

//misc methods
export const getHealth = async () => {
  const response = await fetch(`${apiUrl}/api/health`)
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  setUploadParallelConnections(data.data.upload_parallel_connections)
  return data.data
}

// How many connections an upload may use at once, from the admin setting
// "upload_parallel_connections". It stays at 1 until the setting has loaded.
const MAX_UPLOAD_CONNECTIONS = 8
let uploadParallelConnections = 1
let uploadSettingsLoaded = false

const setUploadParallelConnections = (value) => {
  const parsed = parseInt(value, 10)
  if (Number.isNaN(parsed)) {
    return
  }
  uploadParallelConnections = Math.max(1, Math.min(MAX_UPLOAD_CONNECTIONS, parsed))
  uploadSettingsLoaded = true
}

/**
 * Make sure the upload settings have loaded. Call before starting uploads.
 * @returns {Promise<number>} The number of connections uploads may use
 */
export const loadUploadSettings = async () => {
  if (!uploadSettingsLoaded) {
    try {
      await getHealth()
    } catch (e) {
      // Upload one connection at a time if the setting can't be read
    }
  }
  return uploadParallelConnections
}

// The user's own display choices. null goes back to the admin's default.
export const saveMyPreferences = async (preferences) => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/me/preferences`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(preferences)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getMyProfile = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/users/me`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.user
}

export const createFirstUser = async (user) => {
  const response = await fetch(`${apiUrl}/api/setup`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(user)
  })
  const data = await response.json()
  if (!response.ok) {
    return Promise.reject(data)
  }
  return data.data
}

export const getEmailTemplates = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/email-templates`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.templates
}

// System Stats Methods
export const getSystemStats = async (days = 30) => {
  const response = await fetchWithAuth(`${apiUrl}/api/stats?days=${days}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const updateEmailTemplates = async (templates) => {
  const response = await fetchWithAuth(`${apiUrl}/api/email-templates`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(templates)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

// Database Backup Methods
export const getBackups = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/backups`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const createBackup = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/backups`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const downloadBackup = async (filename) => {
  const response = await fetchWithAuth(`${apiUrl}/api/backups/${encodeURIComponent(filename)}/download`, {
    method: 'GET'
  })
  if (!response.ok) {
    const data = await response.json()
    throw new Error(data.message)
  }
  // Return the response blob for download
  const blob = await response.blob()
  const url = window.URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  document.body.appendChild(a)
  a.click()
  window.URL.revokeObjectURL(url)
  document.body.removeChild(a)
  return true
}

export const deleteBackup = async (filename) => {
  const response = await fetchWithAuth(`${apiUrl}/api/backups/${encodeURIComponent(filename)}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

// Liveshare Methods

export const getLiveshares = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshares
}

export const createLiveshare = async (name, description) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ name, description })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshare
}

export const getLiveshare = async (longId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshare
}

export const updateLiveshare = async (longId, updates) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(updates)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshare
}

export const deleteLiveshare = async (longId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const getLiveshareMembers = async (longId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/members`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const addLiveshareMember = async (longId, email, role) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/members`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ email, role })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.member
}

export const updateLiveshareMember = async (longId, memberId, role) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/members/${memberId}`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ role })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.member
}

export const removeLiveshareMember = async (longId, memberId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/members/${memberId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const getLiveshareFiles = async (longId, { search, tags, type } = {}) => {
  const params = new URLSearchParams()
  if (search) params.set('search', search)
  if (tags && tags.length) params.set('tags', tags.join(','))
  if (type) params.set('type', type)
  const qs = params.toString()
  const url = `${apiUrl}/api/liveshares/${longId}/files${qs ? '?' + qs : ''}`
  const response = await fetchWithAuth(url, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.files
}

export const addLiveshareFiles = async (longId, uploadIds) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/files`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ uploadIds })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.files
}

export const removeLiveshareFile = async (longId, fileId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/files/${fileId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const downloadLiveshareFile = (longId, fileId) => {
  return `${apiUrl}/api/liveshares/${longId}/files/${fileId}/download`
}

export const liveshareFileThumbnailUrl = (longId, fileId) => {
  return `${apiUrl}/api/liveshares/${longId}/files/${fileId}/thumb`
}

export const getLiveshareAvatarUrl = (longId, inviteToken = null) => {
  let url = `${apiUrl}/api/liveshares/${longId}/avatar`
  const params = []
  if (store.jwt) {
    params.push(`token=${store.jwt}`)
  }
  if (inviteToken) {
    params.push(`invite_token=${inviteToken}`)
  }
  if (params.length) {
    url += '?' + params.join('&')
  }
  return url
}

export const getAllLiveshares = async () => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/admin/all`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshares
}

export const setLiveshareLimits = async (id, limits) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/admin/${id}/limits`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(limits)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.liveshare
}

// Liveshare Invite Methods

export const createLiveshareEmailInvite = async (longId, email, role) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/invites/email`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ email, role })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const createLiveshareLinkInvite = async (longId, role, maxUses = null, expiresAt = null) => {
  const body = { role }
  if (maxUses !== null) body.max_uses = maxUses
  if (expiresAt !== null) body.expires_at = expiresAt

  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/invites/link`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(body)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const getLiveshareInvites = async (longId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/invites`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.invites
}

export const revokeLiveshareInvite = async (longId, inviteId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/invites/${inviteId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const getLiveshareInviteInfo = async (token) => {
  const response = await fetch(`${apiUrl}/api/liveshares/invite/${token}`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.status = response.status
    throw error
  }
  return data.data
}

export const acceptLiveshareInvite = async (token) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/invite/${token}/accept`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data
}

export const registerViaLiveshareInvite = async (token, name, email, password, password_confirmation) => {
  const response = await fetch(`${apiUrl}/api/liveshares/invite/${token}/register`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({
      name,
      email,
      password,
      password_confirmation
    })
  })
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.message)
    error.errors = data.data?.errors
    throw error
  }
  const authData = buildAuthSuccessData(data)
  authData.liveshareLongId = data.data.liveshare_long_id
  return authData
}

// -------------------------------------------------------
// Liveshare Tags
// -------------------------------------------------------

export const getLiveshareTags = async (longId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/tags`, {
    method: 'GET',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.tags
}

export const createLiveshareTag = async (longId, name, color = null) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/tags`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ name, color })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.tag
}

export const updateLiveshareTag = async (longId, tagId, updates) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/tags/${tagId}`, {
    method: 'PUT',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify(updates)
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.tag
}

export const deleteLiveshareTag = async (longId, tagId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/tags/${tagId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data
}

export const addLiveshareFileTags = async (longId, fileId, tagIds) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/files/${fileId}/tags`, {
    method: 'POST',
    headers: {
      ...addJsonHeader()
    },
    body: JSON.stringify({ tagIds })
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.tags
}

export const removeLiveshareFileTag = async (longId, fileId, tagId) => {
  const response = await fetchWithAuth(`${apiUrl}/api/liveshares/${longId}/files/${fileId}/tags/${tagId}`, {
    method: 'DELETE',
    headers: {
      ...addJsonHeader()
    }
  })
  const data = await response.json()
  if (!response.ok) {
    throw new Error(data.message)
  }
  return data.data.tags
}

// -------------------------------------------------------
// Liveshare Bulk Download
// -------------------------------------------------------

/**
 * Download multiple liveshare files as a zip.
 * Pass EITHER { fileIds: [...] } OR filter params { search, tags, type }.
 * Returns the URL to POST to. Submit it as a form so the browser streams the zip to disk.
 */
export const downloadLiveshareFiles = (longId) => {
  return `${apiUrl}/api/liveshares/${longId}/files/download`
}

// Private functions
const buildAuthSuccessData = (data) => {
  const decoded = jwtDecode(data.data.access_token)
  return {
    userId: decoded.sub,
    admin: decoded.admin,
    loggedIn: true,
    jwtExpires: decoded.exp,
    jwt: data.data.access_token,
    mustChangePassword: decoded.must_change_password,
    guest: decoded.guest == 1 ? true : false,
    restricted: decoded.restricted ? true : false
  }
}

const passwordChangeRequired = () => {
  toast.error('You must change your password to continue')
  store.showPasswordResetForm()
}

const debouncedPasswordChangeRequired = debounce(passwordChangeRequired, 100)

// Files at least this big are split into parts that upload at the same time.
const PARALLEL_UPLOAD_MIN_FILE_SIZE = 256 * 1024 * 1024

/**
 * Upload a single file using tus protocol
 * @param {File} file - The file to upload
 * @param {Function} onProgress - Progress callback function
 * @param {Function} onComplete - Complete callback function (receives upload URL)
 * @param {Function} onError - Error callback function
 * @param {Object} extraMetadata - Optional additional metadata to include
 * @param {Object} options - Optional settings
 * @param {number} options.parallelParts - How many parts a large file is split
 *   into and uploaded at once. Defaults to the admin setting.
 * @returns {tus.Upload} - The tus upload instance (can be used for pause/resume/abort)
 */
export const uploadFileWithTus = (file, onProgress, onComplete, onError, extraMetadata = {}, options = {}) => {
  // Large files are split into parts that upload over separate connections,
  // which tusd joins back together at the end. Small files aren't worth it:
  // each part costs extra requests and the join copies the whole file.
  const rate = Math.max(0, Number(options.uploadSpeedLimitKbps) || 0) * 125
  const pacedChunkSize = rate > 0 ? Math.max(16384, Math.min(20 * 1024 * 1024, Math.floor(rate / 4))) : 20 * 1024 * 1024
  let patchStarted = 0
  let patchOffset = null
  const parallelParts =
    rate === 0 && file.size >= PARALLEL_UPLOAD_MIN_FILE_SIZE
      ? Math.max(1, Math.min(MAX_UPLOAD_CONNECTIONS, options.parallelParts ?? uploadParallelConnections))
      : 1

  const sessionGuard = createTusSessionGuard(store, refreshSession)
  const startUpload = (skipResume = false) => {
    const tusdEndpoint = getTusdUrl()

    // Create a custom httpStack that rewrites URLs to use the correct origin
    // This handles reverse proxies that don't forward X-Forwarded-Host properly
    const defaultHttpStack = new tus.DefaultHttpStack()
    const urlRewritingHttpStack = {
      createRequest: (method, url) => {
        // Rewrite URL to use correct origin if it's a /files/ request
        if (url.includes('/files/')) {
          try {
            const parsedUrl = new URL(url)

            const uploadId = parsedUrl.pathname.split('/').pop()
            const fixedUrl = tusdEndpoint + uploadId
            url = fixedUrl
          } catch (e) {
            // If parsing fails, use original URL
          }
        }
        return defaultHttpStack.createRequest(method, url)
      },
      getName: () => 'UrlRewritingHttpStack'
    }

    const upload = new tus.Upload(file, {
      endpoint: tusdEndpoint,
      httpStack: urlRewritingHttpStack,
      retryDelays: [0, 1000, 3000, 5000],
      chunkSize: pacedChunkSize,
      parallelUploads: parallelParts,
      removeFingerprintOnSuccess: true, // Clean up fingerprint after successful upload
      metadata: {
        filename: file.name,
        filetype: file.type || 'application/octet-stream',
        ...extraMetadata
      },
      // Do not set Authorization in the static headers option. tus-js-client's
      // browser stack calls XMLHttpRequest.setRequestHeader(), which appends
      // a second value if the header is set again. Set the current Bearer
      // token exactly once in onBeforeRequest, after any refresh.
      onBeforeRequest: async function (req) {
        // Never send an expired/rejected token when a refresh failed.
        await sessionGuard.authorize(req)
        if (rate > 0 && req.getMethod() === 'PATCH') {
          patchStarted = performance.now()
          const offset = req.getHeader('Upload-Offset')
          patchOffset = offset == null ? null : Number(offset)
        }
      },
      onShouldRetry: (error, retryAttempt, options) =>
        sessionGuard.shouldRetry(error, (err) => tus.defaultOptions.onShouldRetry(err, retryAttempt, options)),
      onAfterResponse: async (req, res) => {
        if (rate <= 0 || req.getMethod() !== 'PATCH' || res.getStatus() < 200 || res.getStatus() >= 300) return
        const header = res.getHeader('Upload-Offset')
        const offset = header == null ? NaN : Number(header)
        const bytes = patchOffset !== null && Number.isFinite(offset) ? Math.max(0, offset - patchOffset) : pacedChunkSize
        const wait = bytes / rate * 1000 - (performance.now() - patchStarted)
        if (wait > 0) await new Promise(resolve => setTimeout(resolve, wait))
      },
      onError: (error) => {
        console.error('tus upload error:', error)
        onError(error)
      },
      onProgress: (bytesUploaded, bytesTotal) => {
        const percentage = Math.round((bytesUploaded / bytesTotal) * 100)
        onProgress({
          percentage,
          uploadedBytes: bytesUploaded,
          totalBytes: bytesTotal
        })
      },
      onSuccess: () => {
        // Extract upload ID from the URL (last part of the path)
        const uploadUrl = upload.url
        const uploadId = uploadUrl.split('/').pop()
        onComplete({
          uploadId,
          uploadUrl,
          filename: file.name,
          filesize: file.size,
          filetype: file.type
        })
      }
    })

    if (skipResume) {
      // Start fresh without checking for previous uploads
      upload.start()
    } else {
      // Check for previous uploads to resume
      upload.findPreviousUploads().then(async (previousUploads) => {
        // Filter out uploads with mismatched protocol or host (including port)
        // This prevents resume attempts when the site is accessed from a different URL
        const currentProtocol = window.location.protocol
        const currentHost = window.location.host
        // A parallel upload is stored with the URLs of its parts instead of
        // a single upload URL.
        const previousUploadUrls = (u) => (u.uploadUrl ? [u.uploadUrl] : (u.parallelUploadUrls || []).filter(Boolean))
        const validPreviousUploads = previousUploads.filter((u) => {
          if (rate > 0 && !u.uploadUrl) return false
          const urls = previousUploadUrls(u)
          if (urls.length === 0) {
            return false
          }
          return urls.every((url) => {
            try {
              const uploadUrl = new URL(url)
              return uploadUrl.protocol === currentProtocol && uploadUrl.host === currentHost
            } catch (e) {
              return false
            }
          })
        })

        if (validPreviousUploads.length > 0) {
          const previousUpload = validPreviousUploads[0]
          const urls = previousUploadUrls(previousUpload)

          // Verify with our backend that every upload session still exists
          // If the file was already used to create a share, the session will be gone
          try {
            let allFound = true
            for (const url of urls) {
              const previousUploadId = url.split('/').pop()
              const response = await fetch(`${apiUrl}/api/uploads/verify/${previousUploadId}`, {
                method: 'GET',
                headers: {
                  Authorization: `Bearer ${store.jwt}`
                }
              })
              if (!response.ok) {
                allFound = false
                break
              }
            }

            if (allFound) {
              // Upload session exists in our backend, safe to resume
              upload.resumeFromPreviousUpload(previousUpload)
            } else {
              // Upload session doesn't exist (file was already shared), start fresh
              // Clear the stale fingerprint from localStorage
              clearTusFingerprint(urls[0])
            }
          } catch (e) {
            // If verification fails, be safe and start fresh
            clearTusFingerprint(urls[0])
          }
        }
        upload.start()
      })
    }

    return upload
  }

  return startUpload(false)
}

/**
 * Clear a stale tus fingerprint from localStorage
 */
const clearTusFingerprint = (uploadUrl) => {
  try {
    for (let i = localStorage.length - 1; i >= 0; i--) {
      const key = localStorage.key(i)
      if (key && key.startsWith('tus::')) {
        const value = localStorage.getItem(key)
        // The value is a JSON string containing the uploadUrl
        if (value && value.includes(uploadUrl)) {
          localStorage.removeItem(key)
        }
      }
    }
  } catch (e) {
  }
}

/**
 * Uploads multiple files using tus protocol
 * @param {Array} files - Array of files to upload
 * @param {string} uploadId - Unique ID for this upload batch
 * @param {string} shareName - Name of the share
 * @param {string} shareDescription - Description of the share
 * @param {Array} recipients - Recipients for the share
 * @param {Date} expiryDate - Expiry date for the share
 * @param {string} password - Optional password for the share
 * @param {string} passwordConfirm - Password confirmation
 * @param {Function} onProgress - Progress callback function
 * @param {Function} onComplete - Complete callback function
 * @param {Function} onError - Error callback function
 */
export const uploadFilesInChunks = async (
  files,
  uploadId,
  shareName,
  shareDescription,
  recipients,
  expiryDate,
  password,
  passwordConfirm,
  onProgress,
  onComplete,
  onError,
  limits = {}
) => {
  const connections = limits.uploadSpeedLimitKbps > 0 ? 1 : await loadUploadSettings()

  // Check if we should bundle the files (many small files)
  const useBundle = shouldBundleFiles(files)

  if (useBundle) {
    return uploadBundledFiles(
      files,
      uploadId,
      shareName,
      shareDescription,
      recipients,
      expiryDate,
      password,
      passwordConfirm,
      onProgress,
      onComplete,
      onError,
      limits
    )
  }

  // Standard upload flow for normal file counts/sizes.
  // Spread the connections over the files: upload several files at once, and
  // split large files into parts when there are connections left over. A
  // single file gets all of them. Four or more files get one each.
  const concurrentFiles = Math.max(1, Math.min(connections, files.length))
  const partsPerFile = Math.max(1, Math.floor(connections / concurrentFiles))

  const totalSize = files.reduce((total, file) => total + file.size, 0)
  const uploadedBytesByFile = new Array(files.length).fill(0)
  const results = new Array(files.length)
  const completedFilePaths = []
  // Index of each file uploading right now, mapped to its percentage
  const activeFiles = new Map()

  // Every upload in progress, for pause/resume
  const activeUploads = new Set()
  let stopWatcher = null
  let failed = false

  // Set up a watcher on uploadController.pause to handle pause/resume
  const setupPauseWatcher = () => {
    stopWatcher = watch(
      () => uploadController.pause,
      (isPaused) => {
        activeUploads.forEach((upload) => {
          if (isPaused) {
            upload.abort()
          } else {
            upload.start()
          }
        })
      }
    )
  }

  // Clean up the watcher when done
  const cleanupWatcher = () => {
    if (stopWatcher) {
      stopWatcher()
      stopWatcher = null
    }
  }

  const filePath = (file) => file.fullPath || file.name

  const reportProgress = () => {
    const uploadedBytes = uploadedBytesByFile.reduce((total, bytes) => total + bytes, 0)
    // The "current" file is the earliest one still uploading, so the name
    // shown doesn't flick between files uploading side by side.
    const currentIndex = activeFiles.size > 0 ? Math.min(...activeFiles.keys()) : null
    const currentFile = currentIndex !== null ? files[currentIndex] : null
    const activeUploadProgress = {}
    activeFiles.forEach((percentage, index) => {
      activeUploadProgress[filePath(files[index])] = percentage
    })

    onProgress({
      percentage: totalSize > 0 ? Math.round((uploadedBytes / totalSize) * 100) : 100,
      uploadedBytes,
      totalBytes: totalSize,
      currentFile: Math.min(completedFilePaths.length + 1, files.length),
      totalFiles: files.length,
      currentFileName: currentFile ? currentFile.name : undefined,
      currentFilePath: currentFile ? filePath(currentFile) : undefined,
      currentFileProgress: currentFile ? activeFiles.get(currentIndex) : undefined,
      currentFileUploadedBytes: currentFile ? uploadedBytesByFile[currentIndex] : undefined,
      currentFileTotalBytes: currentFile ? currentFile.size : undefined,
      activeUploads: activeUploadProgress,
      completedFilePaths: [...completedFilePaths]
    })
  }

  const uploadOne = (index) =>
    new Promise((resolve, reject) => {
      const file = files[index]

      // Wait for unpause before starting if currently paused
      const waitForUnpauseAndStart = () => {
        if (failed) {
          return
        }
        if (uploadController.pause) {
          // Check again in a bit
          setTimeout(waitForUnpauseAndStart, 500)
          return
        }
        startUpload()
      }

      const startUpload = () => {
        activeFiles.set(index, 0)
        const upload = uploadFileWithTus(
          file,
          (progress) => {
            uploadedBytesByFile[index] = progress.uploadedBytes
            activeFiles.set(index, progress.percentage)
            reportProgress()
          },
          (uploadResult) => {
            uploadResult.fullPath = file.fullPath
            activeUploads.delete(upload)
            activeFiles.delete(index)
            uploadedBytesByFile[index] = file.size
            completedFilePaths.push(filePath(file))
            reportProgress()
            resolve(uploadResult)
          },
          (error) => {
            activeUploads.delete(upload)
            activeFiles.delete(index)
            reject(error)
          },
          {},
          { parallelParts: partsPerFile, uploadSpeedLimitKbps: limits.uploadSpeedLimitKbps }
        )
        activeUploads.add(upload)
      }

      waitForUnpauseAndStart()
    })

  setupPauseWatcher()

  // Each worker takes the next file off the list until none are left
  let nextIndex = 0
  const worker = async () => {
    while (!failed && nextIndex < files.length) {
      const index = nextIndex++
      results[index] = await uploadOne(index)
    }
  }

  try {
    await Promise.all(Array.from({ length: concurrentFiles }, worker))
  } catch (error) {
    // Stop on first error, and stop the other files uploading alongside it
    failed = true
    activeUploads.forEach((upload) => upload.abort())
    activeUploads.clear()
    cleanupWatcher()
    onError(error)
    return
  }

  cleanupWatcher()

  // All files have been uploaded, now create the share
  // Use retry logic to handle race condition where backend post-finish hooks
  // may still be processing (especially with many small files)
  const filePaths = {}
  results.forEach((r) => {
    filePaths[r.uploadId] = r.fullPath
  })

  const uploadIds = results.map((r) => r.uploadId)
  const maxRetries = 5
  const baseDelayMs = 500
  
  for (let attempt = 0; attempt < maxRetries; attempt++) {
    try {
      const response = await fetchShareFinalization(`${apiUrl}/api/uploads/create-share-from-uploads`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Authorization: `Bearer ${store.jwt}`
        },
        body: JSON.stringify({
          upload_id: uploadId,
          name: shareName,
          description: shareDescription,
          recipients: recipients,
          uploadIds: uploadIds,
          filePaths: filePaths,
          expiry_date: expiryDate,
          password: password,
          password_confirm: passwordConfirm,
          download_speed_limit_kbps: limits.downloadSpeedLimitKbps || 0,
          reverse_share_invite_id: limits.reverseShareInviteId || null
        })
      }, onComplete)

      if (response.ok) {
        const data = await response.json()
        onComplete(data)
        return
      }

      const data = await response.json()
      const errorMessage = data.message || 'Failed to create share from uploads'

      // Check if this is the "not completed" error - worth retrying
      if (errorMessage.includes('not found or not completed') && attempt < maxRetries - 1) {
        const delayMs = baseDelayMs * Math.pow(2, attempt) // 500ms, 1000ms, 2000ms, 4000ms
        await new Promise((resolve) => setTimeout(resolve, delayMs))
        continue
      }

      // Non-retryable error or out of retries
      throw new Error(errorMessage)
    } catch (error) {
      // Network errors or thrown errors from above
      if (attempt === maxRetries - 1) {
        onError(error)
        return
      }

      // If it's a network error, might be worth retrying
      if (!error.message.includes('not found or not completed')) {
        onError(error)
        return
      }
    }
  }
}
