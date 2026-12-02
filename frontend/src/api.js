const API_URL = (import.meta.env.VITE_API_URL || '').replace(/\/$/,'')

export default API_URL

export function apiFetch(path, options = {}) {
  const headers = new Headers(options.headers || {})
  headers.delete('Authorization')
  return fetch(API_URL + path, { ...options, headers, credentials: 'include' })
}
