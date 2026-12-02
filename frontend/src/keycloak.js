import Keycloak from 'keycloak-js'

const url = import.meta.env.VITE_KEYCLOAK_URL
const realm = import.meta.env.VITE_KEYCLOAK_REALM || 'banco-digital'
const clientId = import.meta.env.VITE_KEYCLOAK_CLIENT_ID || 'banco-frontend'

export const keycloak = url ? new Keycloak({ url, realm, clientId }) : null
let initialization = null

export function initKeycloak() {
  if (!keycloak) return Promise.reject(new Error('Keycloak no configurado'))
  if (!initialization) {
    const options = { pkceMethod: 'S256', checkLoginIframe: false }
    if (sessionStorage.getItem('nexo_sso') === '1') options.onLoad = 'check-sso'
    if (new URLSearchParams(window.location.search).get('sso') === '1') {
      options.onLoad = 'login-required'
      options.redirectUri = window.location.origin + '/'
    }
    initialization = keycloak.init(options)
  }
  return initialization
}
