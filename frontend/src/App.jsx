import { keycloak, initKeycloak } from './keycloak'
import API_URL, { apiFetch } from './api'
import React, { useState, useEffect } from 'react'
import LoginView from './Views/LoginView'
import DashboardView from './Views/DashboardView'
import { useDashboardController } from './Controllers/useDashboardController'

export default function App() {
  const [currentUser, setCurrentUser] = useState(null)
  const [authLoading, setAuthLoading] = useState(true)
  const [ssoSession, setSsoSession] = useState(() => sessionStorage.getItem('nexo_sso') === '1')
  const [ssoError, setSsoError] = useState(false)
  const directSso = new URLSearchParams(window.location.search).get('sso') === '1'
  const passwordResetLink = new URLSearchParams(window.location.search).has('password_reset')

  useEffect(() => {
    let cancelled = false
    const bootstrap = async () => {
      if (passwordResetLink) {
        setAuthLoading(false)
        return
      }

      localStorage.removeItem('nexo_token')
      localStorage.removeItem('nexo_user')
      localStorage.removeItem('nexo_sso')

      try {
        let authenticatedWithKeycloak = false
        try {
          authenticatedWithKeycloak = await initKeycloak()
        } catch {
          authenticatedWithKeycloak = false
        }

        if (authenticatedWithKeycloak && keycloak?.token) {
          const response = await fetch(API_URL + '/api/v1/auth/sso', {
            method: 'POST',
            credentials: 'include',
            headers: { Authorization: 'Bearer ' + keycloak.token },
          })
          const result = await response.json()
          if (!response.ok || !result.success || !result.data?.user) {
            throw new Error('No se pudo iniciar la sesión SSO')
          }
          if (!cancelled) {
            setCurrentUser(result.data.user)
            setSsoSession(true)
            sessionStorage.setItem('nexo_sso', '1')
          }
          return
        }

        const response = await apiFetch('/api/v1/auth/me')
        if (response.ok) {
          const result = await response.json()
          if (result.success && result.data?.id_usuario && !cancelled) {
            setCurrentUser(result.data)
            return
          }
        }
        if (directSso) setSsoError(true)
      } catch {
        if (directSso) setSsoError(true)
      } finally {
        if (!cancelled) setAuthLoading(false)
      }
    }

    bootstrap()
    return () => { cancelled = true }
  }, [passwordResetLink])

  const handleLoginSuccess = (user) => {
    setSsoSession(false)
    sessionStorage.removeItem('nexo_sso')
    setCurrentUser(user)
  }

  const handleLogout = async () => {
    const shouldLogoutFromKeycloak = ssoSession
    setCurrentUser(null)
    setSsoSession(false)
    sessionStorage.removeItem('nexo_sso')
    try {
      await apiFetch('/api/v1/auth/logout', { method: 'POST' })
    } catch {
      setSsoError(true)
    }
    if (shouldLogoutFromKeycloak && keycloak) {
      try {
        await initKeycloak()
        await keycloak.logout({ redirectUri: window.location.origin + '/' })
      } catch {
        setSsoError(true)
      }
    }
  }

  const handlePasswordChanged = () => {
    setCurrentUser(null)
    setSsoSession(false)
    setSsoError(false)
    sessionStorage.removeItem('nexo_sso')
  }

  if (authLoading) {
    return <main className="login-page"><div className="login-card" role="status">Comprobando sesión…</div></main>
  }
  if (!currentUser) {
    return <LoginView onLoginSuccess={handleLoginSuccess} ssoError={ssoError} />
  }
  return <AuthenticatedApp user={currentUser} onLogout={handleLogout} onPasswordChanged={handlePasswordChanged} />
}

function AuthenticatedApp({ user, onLogout, onPasswordChanged }) {
  const controller = useDashboardController(user, onLogout)
  return <DashboardView controller={controller} onPasswordChanged={onPasswordChanged} />
}
