// Keep the in-memory access token in sync with the HttpOnly refresh cookie.
// A different account may have signed in in another tab. Never silently
// switch the owner of an in-progress upload (or retry an API call as them).
export function createSessionRefresher(store, refresh) {
  let pending = null
  const ownsSession = (userId) => store.loggedIn && userId != null && Number(store.userId) === Number(userId)
  return async function refreshSession(userId = store.userId, rejectedJwt = null) {
    if (!ownsSession(userId) || !store.jwt) throw new Error('Session changed. Please sign in again.')
    if (rejectedJwt && rejectedJwt !== store.jwt && store.jwtExpires > new Date()) return store.jwt
    if (pending && pending.userId === userId && pending.jwt === store.jwt) return pending.promise

    const originalJwt = store.jwt
    const request = { userId, jwt: originalJwt }
    request.promise = Promise.resolve().then(refresh).then((data) => {
      if (!ownsSession(userId) || store.jwt !== originalJwt) throw new Error('Session changed. Please sign in again.')
      if (Number(data.userId) !== Number(userId) || !data.jwt || !data.loggedIn) {
        throw new Error('Session belongs to a different account. Reopen the invitation or sign in again.')
      }
      store.authSuccess(data)
      return store.jwt
    }).finally(() => {
      if (pending === request) pending = null
    })
    pending = request
    return request.promise
  }
}

// tusd used to wrap a rejected pre-create hook in a 500. Accept that format
// during upgrades as well as a correctly propagated 401. Do not retry a
// forbidden request as another user, or turn a scanner/size error into auth.
export function isTusAuthRejection(error) {
  const status = error.originalResponse?.getStatus() ?? 0
  if (status === 401) return true
  if (status !== 500) return false
  const body = error.originalResponse?.getBody() || ''
  return /unexpected response code from hook endpoint \(401\)/i.test(body)
}

export function createTusSessionGuard(store, refreshSession) {
  const ownerId = store.userId
  let rejectedJwt = null
  return {
    async authorize(req) {
      if (!store.loggedIn || ownerId == null || Number(store.userId) !== Number(ownerId) || !store.jwt) {
        throw new Error('Upload session changed. Reopen the invitation or sign in again.')
      }
      if (rejectedJwt && rejectedJwt === store.jwt) {
        await refreshSession(ownerId, rejectedJwt)
        if (store.jwt === rejectedJwt) throw new Error('Upload session could not be renewed. Reopen the invitation or sign in again.')
      } else if (store.jwtExpires && store.jwtExpires.getTime() < Date.now() + 5 * 60 * 1000) {
        await refreshSession(ownerId)
      }
      if (!store.loggedIn || Number(store.userId) !== Number(ownerId) || !store.jwt) {
        throw new Error('Upload session changed. Reopen the invitation or sign in again.')
      }
      req.setHeader('Authorization', `Bearer ${store.jwt}`)
    },
    shouldRetry(error, defaultRetry) {
      if (isTusAuthRejection(error)) {
        if (typeof navigator !== 'undefined' && navigator.onLine === false) return false
        const header = error.originalRequest?.getHeader('Authorization')
        const failed = typeof header === 'string' && header.startsWith('Bearer ') ? header.slice(7) : null
        if (!failed || !store.loggedIn || Number(store.userId) !== Number(ownerId)) return false
        // Allow parallel requests rejected with the same old JWT to recover,
        // but do not keep refreshing if the server refuses a replacement JWT.
        if (rejectedJwt !== null && rejectedJwt !== failed) return false
        rejectedJwt = failed
        return true
      }
      return defaultRetry(error)
    }
  }
}
